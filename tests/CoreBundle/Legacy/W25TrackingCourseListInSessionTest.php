<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

/**
 * Tracking::get_course_list_in_session_from_student(): codes of the courses a user is subscribed to inside one
 * session (session_rel_course_rel_user), as a map code => code.
 */
final class W25TrackingCourseListInSessionTest extends AbstractApiTest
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

    private function subscribe(int $user, int $session, int $course, int $status = 0): void
    {
        $this->getEntityManager()->getConnection()->insert('session_rel_course_rel_user', [
            'user_id' => $user, 'session_id' => $session, 'c_id' => $course, 'status' => $status,
            'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0,
        ]);
    }

    private function code(string $title, string $code): int
    {
        $course = $this->createCourse($title);
        $this->getEntityManager()->getConnection()->update('course', ['code' => $code], ['id' => $course->getId()]);

        return (int) $course->getId();
    }

    public function testListsTheCodesOfTheCoursesOfTheUserInThatSessionOnly(): void
    {
        $a = $this->code('w25t-a', 'W25TA');
        $b = $this->code('w25t-b', 'W25TB');
        $c = $this->code('w25t-c', 'W25TC');
        $s1 = (int) $this->createSession('w25t-s1')->getId();
        $s2 = (int) $this->createSession('w25t-s2')->getId();
        $u = (int) $this->createUser('w25t-u')->getId();
        $v = (int) $this->createUser('w25t-v')->getId();
        $deleted = (int) $this->createUser('w25t-d')->getId();
        $this->getEntityManager()->getConnection()->update('user', ['active' => -2], ['id' => $deleted]);

        $this->subscribe($u, $s1, $a);
        $this->subscribe($u, $s1, $b, 2);   // coach status: still listed
        $this->subscribe($u, $s2, $c);
        $this->subscribe($v, $s1, $c);
        $this->subscribe($deleted, $s1, $a);

        $list = Tracking::get_course_list_in_session_from_student($u, $s1);
        ksort($list);
        self::assertSame(['W25TA' => 'W25TA', 'W25TB' => 'W25TB'], $list);
        self::assertSame(['W25TC' => 'W25TC'], Tracking::get_course_list_in_session_from_student($u, $s2));
        self::assertSame(['W25TC' => 'W25TC'], Tracking::get_course_list_in_session_from_student($v, $s1));
        // A soft-deleted user is not filtered out.
        self::assertSame(['W25TA' => 'W25TA'], Tracking::get_course_list_in_session_from_student($deleted, $s1));
        // Strings are cast; session 0 and unknown users give an empty list.
        self::assertSame(['W25TC' => 'W25TC'], Tracking::get_course_list_in_session_from_student((string) $v, (string) $s1));
        self::assertSame([], Tracking::get_course_list_in_session_from_student($u, 0));
        self::assertSame([], Tracking::get_course_list_in_session_from_student($u));
        self::assertSame([], Tracking::get_course_list_in_session_from_student($u + 1000000, $s1));
    }

    public function testACourseSubscribedTwiceInTheSameSessionIsListedOnce(): void
    {
        $a = $this->code('w25t-e', 'W25TE');
        $s1 = (int) $this->createSession('w25t-s3')->getId();
        $u = (int) $this->createUser('w25t-w')->getId();
        $this->subscribe($u, $s1, $a);
        $this->subscribe($u, $s1, $a, 2);
        self::assertSame(['W25TE' => 'W25TE'], Tracking::get_course_list_in_session_from_student($u, $s1));
    }
}
