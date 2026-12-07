<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Event;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Pins which connection record Event::eventRemoveVirtualCourseTime() removes: the latest course (and platform)
 * connection whose duration equals the virtual time, filtered by user, course, session and counter.
 */
final class EventTier3CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/events.lib.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
        ChamiloSession::erase('login_as');
    }

    private function courseAccess(int $uid, int $cid, int $sid, string $login, int $seconds, int $counter = 0): int
    {
        $logout = gmdate('Y-m-d H:i:s', strtotime($login.' UTC') + $seconds);
        $this->conn->insert('track_e_course_access', [
            'c_id' => $cid,
            'user_id' => $uid,
            'login_course_date' => $login,
            'logout_course_date' => $logout,
            'counter' => $counter,
            'session_id' => $sid,
            'user_ip' => '127.0.0.1',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function platformLogin(int $uid, string $login, int $seconds): int
    {
        $this->conn->insert('track_e_login', [
            'login_user_id' => $uid,
            'login_date' => $login,
            'user_ip' => '127.0.0.1',
            'logout_date' => gmdate('Y-m-d H:i:s', strtotime($login.' UTC') + $seconds),
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function exists(string $table, string $idColumn, int $id): bool
    {
        return false !== $this->conn->fetchOne("SELECT $idColumn FROM $table WHERE $idColumn = ?", [$id]);
    }

    public function testRemovesOnlyTheLatestCourseConnectionOfTheExactDurationMatchingTheFilters(): void
    {
        $user = $this->getUser('admin');
        $other = $this->getUser('anon');
        $course = $this->getCourse(1);
        $cid = (int) $course->getId();
        $uid = (int) $user->getId();

        $old = $this->courseAccess($uid, $cid, 0, '2020-01-10 08:00:00', 5400);
        $latest = $this->courseAccess($uid, $cid, 0, '2020-01-12 08:00:00', 5400);
        $newestButOtherDuration = $this->courseAccess($uid, $cid, 0, '2020-01-14 08:00:00', 5401);
        $newestButCounter = $this->courseAccess($uid, $cid, 0, '2020-01-15 08:00:00', 5400, 3);
        $inSession = $this->courseAccess($uid, $cid, 4242, '2020-01-16 08:00:00', 5400);
        $otherCourse = $this->courseAccess($uid, $cid + 9999, 0, '2020-01-17 08:00:00', 5400);
        $otherUser = $this->courseAccess((int) $other->getId(), $cid, 0, '2020-01-18 08:00:00', 5400);

        $this->assertTrue(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '01:30:00', 1));
        $this->assertFalse($this->exists('track_e_course_access', 'course_access_id', $latest), 'the latest match goes');
        foreach ([$old, $newestButOtherDuration, $newestButCounter, $inSession, $otherCourse, $otherUser] as $id) {
            $this->assertTrue($this->exists('track_e_course_access', 'course_access_id', $id));
        }

        // Second call removes the next latest one, then nothing matches any more.
        $this->assertTrue(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '01:30:00', 1));
        $this->assertFalse($this->exists('track_e_course_access', 'course_access_id', $old));
        $this->assertFalse(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '01:30:00', 1));

        // The session filter selects the session record only.
        $this->assertTrue(Event::eventRemoveVirtualCourseTime($cid, $uid, 4242, '01:30:00', 1));
        $this->assertFalse($this->exists('track_e_course_access', 'course_access_id', $inSession));
        $this->assertTrue($this->exists('track_e_course_access', 'course_access_id', $otherCourse));
        $this->assertTrue($this->exists('track_e_course_access', 'course_access_id', $otherUser));
        $this->assertTrue($this->exists('track_e_course_access', 'course_access_id', $newestButOtherDuration));
    }

    public function testNonMatchingVirtualTimeRemovesNothingAndHoursOnlyFormatIsAccepted(): void
    {
        $user = $this->getUser('admin');
        $course = $this->getCourse(1);
        $cid = (int) $course->getId();
        $uid = (int) $user->getId();

        $course1h = $this->courseAccess($uid, $cid, 0, '2020-02-10 08:00:00', 3600);
        $login1h = $this->platformLogin($uid, '2020-02-10 08:00:00', 3600);

        $this->assertFalse(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '01:00:01', 1));
        $this->assertFalse(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '00:59:59', 1));
        $this->assertTrue($this->exists('track_e_course_access', 'course_access_id', $course1h));
        $this->assertTrue($this->exists('track_e_login', 'login_id', $login1h));

        // A bare number is a number of hours.
        $this->assertTrue(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '1', 1));
        $this->assertFalse($this->exists('track_e_course_access', 'course_access_id', $course1h));
        $this->assertFalse($this->exists('track_e_login', 'login_id', $login1h));
    }

    public function testRemovesTheLatestPlatformLoginOfTheExactDurationForTheUserOnly(): void
    {
        $user = $this->getUser('admin');
        $other = $this->getUser('anon');
        $course = $this->getCourse(1);
        $cid = (int) $course->getId();
        $uid = (int) $user->getId();

        $old = $this->platformLogin($uid, '2020-03-10 08:00:00', 7200);
        $latest = $this->platformLogin($uid, '2020-03-12 08:00:00', 7200);
        $newestOtherDuration = $this->platformLogin($uid, '2020-03-14 08:00:00', 7199);
        $otherUser = $this->platformLogin((int) $other->getId(), '2020-03-16 08:00:00', 7200);

        // No course connection record matches: the platform record is still removed and reported.
        $this->assertTrue(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '02:00:00', 1));
        $this->assertFalse($this->exists('track_e_login', 'login_id', $latest));
        foreach ([$old, $newestOtherDuration, $otherUser] as $id) {
            $this->assertTrue($this->exists('track_e_login', 'login_id', $id));
        }

        $this->assertTrue(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '02:00:00', 1));
        $this->assertFalse($this->exists('track_e_login', 'login_id', $old));
        $this->assertFalse(Event::eventRemoveVirtualCourseTime($cid, $uid, 0, '02:00:00', 1));
        $this->assertTrue($this->exists('track_e_login', 'login_id', $otherUser));
    }
}
