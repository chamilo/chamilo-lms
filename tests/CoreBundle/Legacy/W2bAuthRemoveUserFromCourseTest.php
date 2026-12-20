<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Auth;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Auth::remove_user_from_course(): a course teacher cannot unsubscribe, and only courses that allow it can be left.
 */
final class W2bAuthRemoveUserFromCourseTest extends AbstractApiTest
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
        ChamiloSession::erase('_user');
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('_cid');
        ChamiloSession::erase('sid');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function course(string $title, int $unsubscribe): array
    {
        $course = $this->createCourse($title);
        $this->conn()->executeStatement('UPDATE course SET unsubscribe = ? WHERE id = ?', [$unsubscribe, $course->getId()]);
        $this->getEntityManager()->clear();

        return [(int) $course->getId(), $course->getCode()];
    }

    private function user(string $name): int
    {
        return (int) $this->createUser($name)->getId();
    }

    private function subscribe(int $userId, int $courseId, int $status): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (c_id, user_id, status, relation_type, visibility, progress, sort, user_course_cat, is_tutor)
             VALUES (?, ?, ?, 0, 1, 0, 0, 0, 0)',
            [$courseId, $userId, $status]
        );
    }

    private function subscribed(int $userId, int $courseId): bool
    {
        return false !== $this->conn()->fetchOne('SELECT id FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$courseId, $userId]);
    }

    private function loginAs(int $userId): void
    {
        ChamiloSession::write('_user', ['id' => $userId]);
    }

    public function testAStudentLeavesACourseThatAllowsIt(): void
    {
        [$courseId, $code] = $this->course('w2b-auth-1', 1);
        $student = $this->user('w2bauth1');
        $this->subscribe($student, $courseId, 5);
        $this->loginAs($student);

        $this->assertTrue((new Auth())->remove_user_from_course($code));
        $this->assertFalse($this->subscribed($student, $courseId));
    }

    public function testACourseThatForbidsUnsubscribingKeepsTheStudent(): void
    {
        [$courseId, $code] = $this->course('w2b-auth-2', 0);
        $student = $this->user('w2bauth2');
        $this->subscribe($student, $courseId, 5);
        $this->loginAs($student);

        $this->assertFalse((new Auth())->remove_user_from_course($code));
        $this->assertTrue($this->subscribed($student, $courseId));
    }

    public function testATeacherOfTheCourseCannotUnsubscribe(): void
    {
        [$courseId, $code] = $this->course('w2b-auth-3', 1);
        $teacher = $this->user('w2bauth3');
        $this->subscribe($teacher, $courseId, 1);
        $this->loginAs($teacher);

        $this->assertFalse((new Auth())->remove_user_from_course($code));
        $this->assertTrue($this->subscribed($teacher, $courseId));
    }

    public function testBeingTeacherOfAnotherCourseDoesNotBlockLeaving(): void
    {
        [$courseId, $code] = $this->course('w2b-auth-4', 1);
        [$otherCourseId] = $this->course('w2b-auth-4b', 1);
        $user = $this->user('w2bauth4');
        $this->subscribe($user, $courseId, 5);
        $this->subscribe($user, $otherCourseId, 1);
        $this->loginAs($user);

        $this->assertTrue((new Auth())->remove_user_from_course($code));
        $this->assertFalse($this->subscribed($user, $courseId));
        $this->assertTrue($this->subscribed($user, $otherCourseId));
    }

    public function testAnotherUserBeingTeacherOfTheCourseDoesNotBlockLeaving(): void
    {
        [$courseId, $code] = $this->course('w2b-auth-5', 1);
        $teacher = $this->user('w2bauth5t');
        $student = $this->user('w2bauth5s');
        $this->subscribe($teacher, $courseId, 1);
        $this->subscribe($student, $courseId, 5);
        $this->loginAs($student);

        $this->assertTrue((new Auth())->remove_user_from_course($code));
        $this->assertFalse($this->subscribed($student, $courseId));
        $this->assertTrue($this->subscribed($teacher, $courseId));
    }
}
