<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SessionManager::removeCoursesFromSession(): the bulk removal of session/session_course_list.php.
 */
final class W22SessionRemoveCoursesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    /**
     * @return array{0: int, 1: int[], 2: int, 3: int}
     */
    private function fixture(): array
    {
        $a = $this->createCourse('w22rm-a');
        $b = $this->createCourse('w22rm-b');
        $c = $this->createCourse('w22rm-c');
        $user = $this->createUser('w22rm-user');
        $session = $this->createSession('w22rm-s')->addCourse($a)->addCourse($b)->addCourse($c);
        $other = $this->createSession('w22rm-other')->addCourse($a);
        $session->addUserInCourse(Session::STUDENT, $user, $a);
        $session->addUserInCourse(Session::STUDENT, $user, $c);
        $other->addUserInCourse(Session::STUDENT, $user, $a);
        $em = $this->getEntityManager();
        $em->flush();
        $conn = $em->getConnection();
        $conn->executeStatement('UPDATE session SET nbr_courses = 3 WHERE id = ?', [$session->getId()]);
        $conn->executeStatement('UPDATE session SET nbr_courses = 1 WHERE id = ?', [$other->getId()]);
        $em->clear();

        return [(int) $session->getId(), [(int) $a->getId(), (int) $b->getId(), (int) $c->getId()], (int) $other->getId(), (int) $user->getId()];
    }

    private function courses(int $sessionId): array
    {
        $ids = array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT c_id FROM session_rel_course WHERE session_id = ?', [$sessionId]));
        sort($ids);

        return $ids;
    }

    private function userRows(int $sessionId): array
    {
        $ids = array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT c_id FROM session_rel_course_rel_user WHERE session_id = ?', [$sessionId]));
        sort($ids);

        return $ids;
    }

    private function nbrCourses(int $sessionId): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT nbr_courses FROM session WHERE id = ?', [$sessionId]);
    }

    public function testOnlyTheGivenCoursesOfTheGivenSessionAreRemovedWithTheirUsersAndTheCounterFollows(): void
    {
        [$sessionId, $courses, $otherId] = $this->fixture();

        SessionManager::removeCoursesFromSession($sessionId, [$courses[0], $courses[2]]);

        $this->assertSame([$courses[1]], $this->courses($sessionId));
        $this->assertSame([], $this->userRows($sessionId), 'the users subscribed through the removed courses go too');
        $this->assertSame(1, $this->nbrCourses($sessionId));
        $this->assertSame([$courses[0]], $this->courses($otherId), 'another session keeps its course');
        $this->assertSame([$courses[0]], $this->userRows($otherId));
        $this->assertSame(1, $this->nbrCourses($otherId));
    }

    public function testACourseNotInTheSessionDoesNotLowerTheCounter(): void
    {
        [$sessionId, $courses] = $this->fixture();
        $foreign = (int) $this->createCourse('w22rm-foreign')->getId();

        SessionManager::removeCoursesFromSession($sessionId, [$foreign, $courses[1]]);

        $this->assertSame([$courses[0], $courses[2]], $this->courses($sessionId));
        $this->assertSame(2, $this->nbrCourses($sessionId), 'only the deleted subscriptions are counted');
    }

    public function testTheCounterNeverGoesBelowZero(): void
    {
        [$sessionId, $courses] = $this->fixture();
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE session SET nbr_courses = 1 WHERE id = ?', [$sessionId]);

        SessionManager::removeCoursesFromSession($sessionId, $courses);

        $this->assertSame([], $this->courses($sessionId));
        $this->assertSame(0, $this->nbrCourses($sessionId));
    }

    public function testAnUnknownSessionChangesNothing(): void
    {
        [$sessionId, $courses] = $this->fixture();

        SessionManager::removeCoursesFromSession($sessionId + 99999, $courses);

        $this->assertSame($courses, $this->courses($sessionId));
        $this->assertSame(3, $this->nbrCourses($sessionId));
    }
}
