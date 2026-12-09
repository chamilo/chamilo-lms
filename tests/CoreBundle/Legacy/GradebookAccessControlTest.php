<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use AbstractLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use GradebookUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\UuidV4;

/**
 * Access control of the legacy gradebook pages (public/main/gradebook, inc/ajax/gradebook.ajax.php).
 *
 * The pages take category/evaluation/link/result/certificate ids from the request and used to read or write
 * them whatever their course. GradebookUtils::{category,evaluation,link,result,certificate}BelongsToCourse()
 * are the guard predicates (tested here for behaviour); the pages call them through
 * protectElementInCurrentCourse(), which ends the request (api_not_allowed) and therefore is pinned at source
 * level. Fixtures (prefix "ga_") are prepared inserts on courses 1/2.
 */
final class GradebookAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const GRADEBOOK_DIR = __DIR__.'/../../../public/main/gradebook/';

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/gradebook/index.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $_GET = [];
        $_POST = [];
        ChamiloSession::write('_user', ['id' => 1, 'user_id' => 1]);
        Container::getEntityManager()->clear();
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function session(): int
    {
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status) VALUES (?, 0, 0, 0, 1, 0)',
            ['ga_session_'.(++$this->seq)]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function subscribe(int $userId, int $courseId, int $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, status, relation_type, sort, user_course_cat, is_tutor, progress)
             VALUES (?, ?, ?, 0, 0, 0, 0, 0)',
            [$userId, $courseId, $status]
        );
    }

    /**
     * Switches the current user for both identity sources canManageGradebookItem() relies on: the legacy
     * session (api_get_user_id(), read by api_is_coach() and CourseManager::isCourseTeacher()) and the
     * security token (api_is_platform_admin(), read by SessionManager::canManageSessionId()).
     */
    private function actAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_user', ['id' => $user->getId(), 'user_id' => $user->getId()]);
    }

    /**
     * gradebook.php ("my personal gradebook") runs with $cidReset set, so it has no ambient course/session
     * at all and GradebookUtils::canManageGradebookItem()
     * is the guard its own actions use instead, scoped to the course/session/owner of the loaded object itself.
     */
    public function testCanManageGradebookItemAllowsAnAdminRegardlessOfCourseSessionOrOwner(): void
    {
        $admin = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );

        $this->assertTrue(GradebookUtils::canManageGradebookItem(2, 0, 999999));
        $this->assertTrue(GradebookUtils::canManageGradebookItem(null, null, 999999), 'a personal item of another user');
    }

    public function testCanManageGradebookItemRequiresBeingATeacherOfTheSpecificCourse(): void
    {
        $courseId = (int) $this->createCourse('gb-course-'.uniqid())->getId();
        $otherCourseId = (int) $this->createCourse('gb-other-'.uniqid())->getId();
        $teacher = $this->createUser('gb_teacher');
        $this->subscribe((int) $teacher->getId(), $courseId, 1);
        $this->actAs($teacher);

        $this->assertTrue(GradebookUtils::canManageGradebookItem($courseId, 0, null));
        $this->assertFalse(GradebookUtils::canManageGradebookItem($otherCourseId, 0, null), 'not a teacher of course 2');

        $student = $this->createUser('gb_student');
        $this->subscribe((int) $student->getId(), $courseId, 5);
        $this->actAs($student);

        $this->assertFalse(GradebookUtils::canManageGradebookItem($courseId, 0, null), 'subscribed as a student, not a teacher');
    }

    public function testCanManageGradebookItemAllowsTheCourseCoachOfTheSpecificSessionOnly(): void
    {
        $courseId = (int) $this->createCourse('gb-course-'.uniqid())->getId();
        $coach = $this->createUser('gb_coach');
        $sessionA = $this->session();
        $sessionB = $this->session();
        $this->conn->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, 2, 1, 0, 0)',
            [$sessionA, $courseId, $coach->getId()]
        );
        $this->actAs($coach);

        $this->assertTrue(GradebookUtils::canManageGradebookItem($courseId, $sessionA, null));
        $this->assertFalse(GradebookUtils::canManageGradebookItem($courseId, $sessionB, null), 'not a coach of session B');
    }

    public function testCanManageGradebookItemScopesASessionAdminToTheSessionsTheyManage(): void
    {
        $sessionAdmin = $this->createUser('gb_session_admin', '', '', 'ROLE_SESSION_MANAGER');
        $sessionA = $this->createSession('gb_session_a');
        $sessionB = $this->createSession('gb_session_b');
        $sessionA->addSessionAdmin($sessionAdmin);
        self::getContainer()->get(SessionRepository::class)->update($sessionA);
        $this->actAs($sessionAdmin);

        $this->assertTrue(GradebookUtils::canManageGradebookItem(1, (int) $sessionA->getId(), null));
        $this->assertFalse(
            GradebookUtils::canManageGradebookItem(1, (int) $sessionB->getId(), null),
            'a session admin of session A must not manage session B'
        );
    }

    public function testCanManageGradebookItemOnlyTheOwnerMayManageAPersonalItemWithNoCourse(): void
    {
        $owner = $this->createUser('gb_owner');
        $stranger = $this->createUser('gb_stranger');

        $this->actAs($owner);
        $this->assertTrue(GradebookUtils::canManageGradebookItem(null, null, (int) $owner->getId()));

        $this->actAs($stranger);
        $this->assertFalse(GradebookUtils::canManageGradebookItem(null, null, (int) $owner->getId()));
    }

    public function testGradebookElementsBelongToOneCourseAndSessionOnly(): void
    {
        $courseId = (int) $this->createCourse('gb-scope-'.uniqid())->getId();
        $otherCourseId = (int) $this->createCourse('gb-scope-other-'.uniqid())->getId();
        $sessionId = $this->session();
        $this->conn->insert('gradebook_category', [
            'c_id' => $courseId, 'session_id' => $sessionId, 'title' => 'ga_category', 'weight' => 100,
            'visible' => 1, 'locked' => 0, 'generate_certificates' => 0, 'is_requirement' => 0,
        ]);
        $categoryId = (int) $this->conn->lastInsertId();

        $this->assertTrue(GradebookUtils::categoryBelongsToCourse($categoryId, $courseId, $sessionId));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($categoryId, $otherCourseId, $sessionId));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($categoryId, $courseId, 0), 'not the base course');
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($categoryId, $courseId, $this->session()));
    }

    public function testThePersonalGradebookChecksEveryItemItActsOn(): void
    {
        $source = (string) file_get_contents(self::GRADEBOOK_DIR.'gradebook.php');

        $this->assertSame(21, substr_count($source, 'GradebookUtils::canManageGradebookItem('));
        $this->assertStringContainsString('$link = LinkFactory :: load($id);', $source);
    }
}
