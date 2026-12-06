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
use UserManager;

/**
 * session/session_course_edit.php: the tutors currently set on the course of the session (read with a raw query,
 * now SessionManager::getCoachesByCourseSession) and the teachers offered as tutors
 * (UserManager::getActiveTeacherRowsForTutorSelection).
 */
final class W22SessionCourseEditQueriesTest extends AbstractApiTest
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
     * The statement the page used to run, kept here as the reference of the behaviour.
     *
     * @return int[]
     */
    private function legacyTutorIds(int $sessionId, int $courseId): array
    {
        $table = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $sql = "SELECT user_id
        FROM $table
        WHERE session_id = $sessionId
          AND c_id = $courseId
          AND status = ".Session::COURSE_COACH;
        $ids = [];
        $result = Database::query($sql);
        while ($row = Database::fetch_array($result)) {
            $ids[] = (int) $row['user_id'];
        }
        sort($ids);

        return $ids;
    }

    private function newTutorIds(int $sessionId, int $courseId): array
    {
        $ids = array_map('intval', SessionManager::getCoachesByCourseSession($sessionId, $courseId));
        sort($ids);

        return $ids;
    }

    public function testTheTutorsOfTheCourseInTheSessionAreTheSameAsBefore(): void
    {
        $course = $this->createCourse('w22sce-c1');
        $otherCourse = $this->createCourse('w22sce-c2');
        $coach = $this->createUser('w22sce-coach');
        $student = $this->createUser('w22sce-student');
        $otherCoach = $this->createUser('w22sce-other');
        $session = $this->createSession('w22sce-s1')->addCourse($course)->addCourse($otherCourse);
        $otherSession = $this->createSession('w22sce-s2')->addCourse($course);
        $session->addUserInCourse(Session::COURSE_COACH, $coach, $course);
        $session->addUserInCourse(Session::STUDENT, $student, $course);
        $session->addUserInCourse(Session::COURSE_COACH, $otherCoach, $otherCourse);
        $otherSession->addUserInCourse(Session::COURSE_COACH, $otherCoach, $course);
        $this->getEntityManager()->flush();

        $expected = [(int) $coach->getId()];
        $this->assertSame($expected, $this->legacyTutorIds((int) $session->getId(), (int) $course->getId()));
        $this->assertSame($expected, $this->newTutorIds((int) $session->getId(), (int) $course->getId()));
        $this->assertSame([], $this->newTutorIds((int) $session->getId() + 99999, (int) $course->getId()));
    }

    private function teacher(string $username, string $first, string $last, int $status = 1, int $active = 1): int
    {
        $id = (int) $this->createUser($username)->getId();
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ?, status = ?, active = ? WHERE id = ?',
            [$first, $last, $status, $active, $id]
        );

        return $id;
    }

    /**
     * @return int[]
     */
    private function offered(bool $firstNameFirst, ?int $urlId, string $tag): array
    {
        $ids = [];
        foreach (UserManager::getActiveTeacherRowsForTutorSelection($firstNameFirst, $urlId) as $row) {
            if (str_starts_with($row['username'], $tag)) {
                $ids[] = (int) $row['user_id'];
            }
        }

        return $ids;
    }

    public function testOnlyActiveTeachersAreOffered(): void
    {
        $teacher = $this->teacher('w22tut-a', 'w22a', 'x');
        $this->teacher('w22tut-student', 'w22b', 'x', 5);
        $this->teacher('w22tut-inactive', 'w22c', 'x', 1, 0);
        $this->teacher('w22tut-hr', 'w22d', 'x', DRH);

        $this->assertSame([$teacher], $this->offered(true, null, 'w22tut'));
        $this->assertSame([$teacher], $this->offered(true, api_get_current_access_url_id(), 'w22tut'));
    }

    public function testTheOrderFollowsTheConventionAndTheUsernameBreaksTies(): void
    {
        // The users with the same names are created in the reverse order of their usernames.
        $a = $this->teacher('w22ord-3', 'w22b', 'w22z');
        $c = $this->teacher('w22ord-2', 'w22a', 'w22y');
        $b = $this->teacher('w22ord-1', 'w22a', 'w22y');
        $d = $this->teacher('w22ord-0', 'w22a', 'w22zz');

        $this->assertSame([$b, $c, $d, $a], $this->offered(true, null, 'w22ord'));
        $this->assertSame([$b, $c, $a, $d], $this->offered(false, null, 'w22ord'));
    }

    public function testMultipleUrlsKeepOnlyTheTeachersOfTheUrl(): void
    {
        $in = $this->teacher('w22url-in', 'w22a', 'x');
        $out = $this->teacher('w22url-out', 'w22b', 'x');
        $urlId = (int) api_get_current_access_url_id();
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$out]);

        $this->assertSame([$in], $this->offered(true, $urlId, 'w22url'));
        $this->assertSame([$in, $out], $this->offered(true, null, 'w22url'));
        $this->assertSame([], $this->offered(true, $urlId + 99999, 'w22url'));
    }
}
