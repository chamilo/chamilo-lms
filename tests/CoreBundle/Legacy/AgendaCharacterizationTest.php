<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Agenda;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\UuidV4;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization of the legacy Agenda class (public/main/inc/lib/agenda.lib.php).
 *
 * The calendar tool runs on Vue + API Platform (CCalendarEvent resources); what survives of the class is the
 * write/read path used by course creation, the work tool deadline, the cron CSV import and the Bbb plugin:
 * constructor, addEvent(), editEvent(), get_event(), parseSendToArray(). Everything built on raw SQL against the
 * pre-2.0 tables (personal/global agenda, resize/move, attachments, repeats) is dead and broken, see the decisions
 * file; a few cheap pins document that. Fixtures are raw prepared inserts or addEvent() itself; tags "ag_".
 * The platform timezone is fixed to Asia/Tokyo (UTC+9, no DST) so local-to-UTC conversions are exact.
 */
final class AgendaCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    /**
     * @var array<int, array{id: int, code: string}> keyed 1 (own course) and 2 (other course)
     */
    private array $courses = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/../../../public/main/inc/lib/agenda.lib.php';
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/calendar/agenda.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        // The test database of 2.0 has no demo courses: the test creates its own.
        foreach ([1, 2] as $n) {
            $course = $this->createCourse('ag_course_'.$n);
            $this->courses[$n] = ['id' => (int) $course->getId(), 'code' => $course->getCode()];
        }
        $this->setContext(1, 1);
    }

    // ---------------------------------------------------------------- helpers

    private function setContext(int $userId, ?int $courseId, int $sessionId = 0): void
    {
        \ChamiloSession::write('_user', ['id' => $userId, 'user_id' => $userId]);
        if (null !== $courseId) {
            $code = $this->courses[$courseId]['code'];
            \ChamiloSession::write('_real_cid', $this->courses[$courseId]['id']);
            \ChamiloSession::write('_cid', $code);
            \ChamiloSession::write('_course', api_get_course_info($code));
        } else {
            \ChamiloSession::erase('_real_cid');
            \ChamiloSession::erase('_cid');
            \ChamiloSession::erase('_course');
        }
        \ChamiloSession::write('sid', $sessionId);
        \ChamiloSession::write('gid', 0);
        \ChamiloSession::write('system_timezone', 'Asia/Tokyo');
        \ChamiloSession::erase('login_as');
        Container::getEntityManager()->clear();
        // ResourceListener takes the creator of a new resource from the security token, as in a real request.
        $user = $this->getUser(1 === $userId ? 'admin' : 'anon');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    private function agenda(string $type = 'course', ?int $courseId = 1, bool $canEdit = true): Agenda
    {
        $agenda = new Agenda($type);
        // The constructor already took the course of the context; null means "no course at all".
        $agenda->set_course(null === $courseId ? ['real_id' => 0] : api_get_course_info($this->courses[$courseId]['code']));
        $agenda->setIsAllowedToEdit($canEdit);

        return $agenda;
    }

    /**
     * Inserts an event of a course the way the repository would: node + event + course link.
     */
    private function event(int $courseId = 1, string $title = '', ?int $parentEventId = null): int
    {
        $n = ++$this->seq;
        $typeId = (int) $this->conn->fetchOne("SELECT id FROM resource_type WHERE title = 'events'");
        $now = '2020-01-01 00:00:00';
        $this->conn->executeStatement(
            'INSERT INTO resource_node (resource_type_id, creator_id, title, slug, level, path, created_at, updated_at, public, uuid)
             VALUES (?, 1, ?, ?, 1, ?, ?, ?, 0, ?)',
            [$typeId, 'ag_node_'.$n, 'ag-node-'.$n.'-'.uniqid(), 'ag-node-'.$n.'-'.uniqid().'/', $now, $now, UuidV4::v4()->toBinary()]
        );
        $nodeId = (int) $this->conn->lastInsertId();
        $this->conn->insert('c_calendar_event', [
            'resource_node_id' => $nodeId,
            'parent_event_id' => $parentEventId,
            'title' => '' !== $title ? $title : 'ag_event_'.$n,
            'content' => 'ag_content_'.$n,
            'start_date' => '2030-06-14 00:00:00',
            'end_date' => '2030-06-14 01:00:00',
            'all_day' => 0,
            'comment' => 'ag_comment',
            'color' => '#112233',
            'collective' => 0,
            'subscription_visibility' => 0,
            'max_attendees' => 0,
        ]);
        $id = (int) $this->conn->lastInsertId();
        $this->conn->insert('resource_link', [
            'resource_node_id' => $nodeId,
            'c_id' => $this->courses[$courseId]['id'],
            'visibility' => 2,
            'display_order' => 0,
            'resource_type_group' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    private function row(int $iid): array
    {
        return $this->conn->fetchAssociative('SELECT * FROM c_calendar_event WHERE iid = ?', [$iid]);
    }

    /** @return list<array<string, mixed>> */
    private function links(int $iid): array
    {
        return $this->conn->fetchAllAssociative(
            'SELECT l.* FROM resource_link l INNER JOIN c_calendar_event e ON e.resource_node_id = l.resource_node_id
             WHERE e.iid = ? ORDER BY l.id',
            [$iid]
        );
    }

    // ---------------------------------------------------------------- constructor

    // ---------------------------------------------------------------- parseSendToArray

    // ---------------------------------------------------------------- addEvent

    // ---------------------------------------------------------------- get_event

    public function testGetEventOfAnotherCourseIsNotReturned(): void
    {
        // Access control: the event id may come from a request, an event of course 2 must not be readable
        // through the agenda of course 1.
        $foreign = $this->event(2, 'ag_foreign');

        $this->assertNull($this->agenda('course', 1)->get_event($foreign));
        $this->assertSame('ag_foreign', $this->agenda('course', 2)->get_event($foreign)['title']);
    }

    public function testGetEventOfAnEventWithoutLinkIsReturnedThroughItsParentCourse(): void
    {
        // An event created without recipients has no resource link (see testAddEventWithoutRecipients...); it
        // still belongs to the course through its parent node, so the work tool can find its own event again.
        $id = $this->agenda()->addEvent('2030-06-14 09:00:00', '2030-06-14 10:00:00', 'false', 'ag_nolink', '');
        Container::getEntityManager()->clear();

        $this->assertSame('ag_nolink', $this->agenda('course', 1)->get_event($id)['title']);
        $this->assertNull($this->agenda('course', 2)->get_event($id));
    }

    // ---------------------------------------------------------------- editEvent

    public function testEditEventOfAnotherCourseIsRefused(): void
    {
        // Access control: a teacher of course 1 must not change an event of course 2 by passing its id.
        $foreign = $this->event(2, 'ag_foreign');

        $result = $this->agenda('course', 1)->editEvent($foreign, '2031-01-02 08:00:00', '2031-01-02 09:00:00', 'false', 'ag_overwritten', 'c');

        $this->assertFalse($result);
        $this->assertSame('ag_foreign', $this->row($foreign)['title']);
        $this->assertTrue($this->agenda('course', 2)->editEvent($foreign, '2031-01-02 08:00:00', '2031-01-02 09:00:00', 'false', 'ag_by_owner', 'c'));
        $this->assertSame('ag_by_owner', $this->row($foreign)['title']);
    }

    /** @return list<int> */
    private function linkedUsers(int $iid): array
    {
        return array_values(array_filter(array_map(
            static fn (array $l): int => (int) $l['user_id'],
            $this->links($iid)
        )));
    }

    // ---------------------------------------------------------------- dead and broken, pinned cheaply

    public function testDeleteEventOfAnotherCourseIsRefused(): void
    {
        // Access control: deleteEvent() reads the course from the context but the event only by id.
        $foreign = $this->event(2, 'ag_foreign');

        ob_start();
        $this->agenda('course', 1)->deleteEvent($foreign);
        ob_end_clean();

        $this->assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM c_calendar_event WHERE iid = ?', [$foreign]));
    }

    private function session(): int
    {
        $this->conn->insert('session', [
            'title' => 'ag_session_'.(++$this->seq).'_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }
}
