<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use MySpace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Pins what the learner access reports of the "my space" tool read from track_e_course_access:
 * MySpace::get_connections_to_course(), get_connections_to_course_by_date() and getStats()
 * (public/main/inc/lib/myspace.lib.php), including the per-visit time cap, the session filter, the date
 * ranges (the end day is inclusive) and the SEC_TO_TIME() text format of getStats().
 * Fixtures use the "msp6" prefix.
 */
final class MySpaceCourseAccessCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private array $course;
    private array $otherCourse;
    private int $user;
    private int $otherUser;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new Session(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/inc/ajax/myspace.ajax.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($container->get('doctrine')->getManager());
        $this->conn = $container->get('doctrine')->getConnection();

        $this->course = ['real_id' => (int) $this->createCourse('msp6_c1')->getId()];
        $this->otherCourse = ['real_id' => (int) $this->createCourse('msp6_c2')->getId()];
        $this->user = (int) $this->createUser('msp6_u1')->getId();
        $this->otherUser = (int) $this->createUser('msp6_u2')->getId();
        $this->conn->executeStatement("DELETE FROM settings WHERE variable = 'max_time_spent_per_session_threshold'");
        $this->conn->executeStatement("DELETE FROM settings WHERE variable = 'hide_ip_address'");
    }

    private function access(
        string $in,
        ?string $out,
        int $session = 0,
        ?int $user = null,
        ?array $course = null,
        string $ip = '10.0.0.1'
    ): void {
        $this->conn->executeStatement(
            'INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip)
             VALUES (?, ?, ?, ?, 1, ?, ?)',
            [$user ?? $this->user, ($course ?? $this->course)['real_id'], $in, $out, $session, $ip]
        );
    }

    private function setCap(int $minutes): void
    {
        $this->conn->executeStatement("DELETE FROM settings WHERE variable = 'max_time_spent_per_session_threshold'");
        $this->conn->executeStatement(
            "INSERT INTO settings (access_url, variable, subkey, type, category, selected_value, title, comment, scope, subkeytext, access_url_locked, access_url_changeable, confidential)
             VALUES (1, 'max_time_spent_per_session_threshold', NULL, 'text', 'tracking', ?, 'msp6', 'msp6', NULL, NULL, 0, 0, 0)",
            [(string) $minutes]
        );
    }

    private function setHideIp(string $value): void
    {
        $this->conn->executeStatement(
            "INSERT INTO settings (access_url, variable, subkey, type, category, selected_value, title, comment, scope, subkeytext, access_url_locked, access_url_changeable, confidential)
             VALUES (1, 'hide_ip_address', NULL, 'text', 'tracking', ?, 'msp6', 'msp6', NULL, NULL, 0, 0, 0)",
            [$value]
        );
    }

    public function testConnectionsToCourseListsLoginAndLogoutOldestFirst(): void
    {
        $this->access('2001-03-03 10:00:00', '2001-03-03 11:00:00');
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:30:00');
        $this->access('2001-03-02 10:00:00', null);

        $this->assertSame([
            ['login' => '2001-03-01 10:00:00', 'logout' => '2001-03-01 10:30:00'],
            ['login' => '2001-03-02 10:00:00', 'logout' => null],
            ['login' => '2001-03-03 10:00:00', 'logout' => '2001-03-03 11:00:00'],
        ], MySpace::get_connections_to_course($this->user, $this->course));
    }

    public function testConnectionsToCourseAreScopedByUserCourseAndSession(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:01:00');
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:01:00', 7001);
        $this->access('2001-03-03 10:00:00', '2001-03-03 10:01:00', 7002);
        $this->access('2001-03-04 10:00:00', '2001-03-04 10:01:00', 0, $this->otherUser);
        $this->access('2001-03-05 10:00:00', '2001-03-05 10:01:00', 0, null, $this->otherCourse);

        $logins = static fn (array $rows): array => array_column($rows, 'login');

        $this->assertSame(['2001-03-01 10:00:00'], $logins(MySpace::get_connections_to_course($this->user, $this->course)));
        $this->assertSame(['2001-03-01 10:00:00'], $logins(MySpace::get_connections_to_course($this->user, $this->course, '0')));
        $this->assertSame(['2001-03-02 10:00:00'], $logins(MySpace::get_connections_to_course($this->user, $this->course, 7001)));
        $this->assertSame(['2001-03-03 10:00:00'], $logins(MySpace::get_connections_to_course($this->user, $this->course, '7002')));
        $this->assertSame([], MySpace::get_connections_to_course($this->user, $this->course, 7003));
        $this->assertSame(['2001-03-04 10:00:00'], $logins(MySpace::get_connections_to_course($this->otherUser, $this->course)));
        $this->assertSame(['2001-03-05 10:00:00'], $logins(MySpace::get_connections_to_course($this->user, $this->otherCourse)));
    }

    public function testByDateReturnsLoginLogoutDurationAndIpOldestFirst(): void
    {
        $this->access('2001-03-03 10:00:00', '2001-03-03 10:01:40', 0, null, null, '10.0.0.3');
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:00:05', 0, null, null, '10.0.0.2');

        $rows = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, '2001-03-01', '2001-03-31');

        $this->assertSame([
            ['login' => '2001-03-02 10:00:00', 'logout' => '2001-03-02 10:00:05', 'duration' => 5],
            ['login' => '2001-03-03 10:00:00', 'logout' => '2001-03-03 10:01:40', 'duration' => 100],
        ], $rows);

        $this->setHideIp('false'); // the IP is hidden unless the setting is explicitly not 'true'
        $withIp = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, '2001-03-01', '2001-03-31', true);
        $this->assertSame(['10.0.0.2', '10.0.0.3'], array_column($withIp, 'user_ip'));
        $this->assertSame(['login', 'logout', 'duration', 'user_ip'], array_keys($withIp[0]));
    }

    public function testByDateHidesTheIpWhenTheSettingSaysSo(): void
    {
        $this->setHideIp('true');
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:00:05');

        $rows = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, '2001-03-01', '2001-03-31', true);

        $this->assertSame(['login', 'logout', 'duration'], array_keys($rows[0]));
    }

    public function testByDateRangeIsInclusiveOfTheEndDayAndNeedsLoginAndLogoutInsideIt(): void
    {
        $this->access('2001-02-28 23:59:59', '2001-03-01 00:00:10'); // login before the range
        $this->access('2001-03-01 00:00:00', '2001-03-01 00:00:10'); // first second of the range
        $this->access('2001-03-05 23:59:00', '2001-03-05 23:59:50'); // last day of the range
        $this->access('2001-03-05 23:59:50', '2001-03-06 00:00:10'); // logout after midnight of end + 1 day: out
        $this->access('2001-03-05 23:59:50', '2001-03-06 00:00:00'); // logout exactly at end + 1 day: in
        $this->access('2001-03-06 00:00:01', '2001-03-06 00:00:10'); // after the range
        $this->access('2001-03-03 10:00:00', null); // no logout: never listed

        $rows = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, '2001-03-01', '2001-03-05');

        $this->assertSame(
            ['2001-03-01 00:00:00', '2001-03-05 23:59:00', '2001-03-05 23:59:50'],
            array_column($rows, 'login')
        );
    }

    public function testByDateIsScopedByUserCourseAndSession(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:01:00');
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:01:00', 7001);
        $this->access('2001-03-03 10:00:00', '2001-03-03 10:01:00', 0, $this->otherUser);
        $this->access('2001-03-04 10:00:00', '2001-03-04 10:01:00', 0, null, $this->otherCourse);

        $logins = fn ($user, $course, $session): array => array_column(
            MySpace::get_connections_to_course_by_date($user, $course, $session, '2001-03-01', '2001-03-31'),
            'login'
        );

        $this->assertSame(['2001-03-01 10:00:00'], $logins($this->user, $this->course, 0));
        $this->assertSame(['2001-03-01 10:00:00'], $logins($this->user, $this->course, '0'));
        $this->assertSame(['2001-03-02 10:00:00'], $logins($this->user, $this->course, 7001));
        $this->assertSame([], $logins($this->user, $this->course, 7002));
        $this->assertSame(['2001-03-03 10:00:00'], $logins($this->otherUser, $this->course, 0));
        $this->assertSame(['2001-03-04 10:00:00'], $logins($this->user, $this->otherCourse, 0));
    }

    public function testByDateCapsEachVisitAtTheConfiguredMinutesAndFloorsAtZero(): void
    {
        $this->setCap(1);
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:10:00');
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:00:30');
        $this->access('2001-03-03 10:00:00', '2001-03-03 10:00:00');

        $rows = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, '2001-03-01', '2001-03-31');

        $this->assertSame([60, 30, 0], array_column($rows, 'duration'));
    }

    public function testByDateCapDefaultsToSixHours(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 20:00:00');

        $rows = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, '2001-03-01', '2001-03-31');

        $this->assertSame([21600], array_column($rows, 'duration'));
    }

    public function testByDateWithoutCourseInfoIsEmpty(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:01:00');

        $this->assertSame([], MySpace::get_connections_to_course_by_date($this->user, [], 0, '2001-03-01', '2001-03-31'));
    }

    public function testStatsFormatsTotalAndAverageLikeSecToTimeAndCountsEveryVisit(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:01:40'); // 100 s
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:00:51'); // 51 s
        $this->access('2001-03-03 10:00:00', null); // no logout: no time, still counted

        $stats = MySpace::getStats($this->user, $this->course, 0);

        $this->assertSame(['avg', 'total', 'times'], array_keys($stats));
        $this->assertSame('00:01:15.5000', $stats['avg']);
        $this->assertSame('00:02:31', $stats['total']);
        $this->assertSame(3, $stats['times']);
    }

    public function testStatsOfWholeSecondsAverageKeepTheFractionDigits(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:01:00'); // 60 s
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:03:00'); // 180 s

        $stats = MySpace::getStats($this->user, $this->course, 0);

        $this->assertSame('00:02:00.0000', $stats['avg']);
        $this->assertSame('00:04:00', $stats['total']);
        $this->assertSame(2, $stats['times']);
    }

    public function testStatsOfNoVisitIsNullTimesAndZeroCount(): void
    {
        $stats = MySpace::getStats($this->user, $this->course, 0);

        $this->assertSame(['avg' => null, 'total' => null, 'times' => 0], $stats);
    }

    public function testStatsWithoutCourseInfoIsEmpty(): void
    {
        $this->assertSame([], MySpace::getStats($this->user, [], 0));
    }

    public function testStatsCapsEachVisitAndFloorsNegativeOnesAtZero(): void
    {
        $this->setCap(1);
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:10:00'); // capped to 60
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:00:30'); // 30
        $this->access('2001-03-03 10:00:00', '2001-03-03 09:00:00'); // negative: 0

        $stats = MySpace::getStats($this->user, $this->course, 0);

        $this->assertSame('00:01:30', $stats['total']);
        $this->assertSame('00:00:30.0000', $stats['avg']);
        $this->assertSame(3, $stats['times']);
    }

    public function testStatsTotalSaturatesLikeSecToTimeAt838Hours(): void
    {
        $this->setCap(30000); // 500 hours per visit
        $this->access('2001-03-01 00:00:00', '2001-03-21 00:00:00'); // 480 h
        $this->access('2001-04-01 00:00:00', '2001-04-21 00:00:00'); // 480 h

        $stats = MySpace::getStats($this->user, $this->course, 0);

        $this->assertSame('838:59:59', $stats['total']);
        $this->assertSame('480:00:00.0000', $stats['avg']);
    }

    public function testStatsAreScopedByUserCourseAndSession(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:00:10');
        $this->access('2001-03-02 10:00:00', '2001-03-02 10:00:20', 7001);
        $this->access('2001-03-03 10:00:00', '2001-03-03 10:00:40', 0, $this->otherUser);
        $this->access('2001-03-04 10:00:00', '2001-03-04 10:01:20', 0, null, $this->otherCourse);

        $this->assertSame('00:00:10', MySpace::getStats($this->user, $this->course, 0)['total']);
        $this->assertSame('00:00:10', MySpace::getStats($this->user, $this->course, '0')['total']);
        $this->assertSame('00:00:20', MySpace::getStats($this->user, $this->course, 7001)['total']);
        $this->assertSame(0, MySpace::getStats($this->user, $this->course, 7002)['times']);
        $this->assertSame('00:00:40', MySpace::getStats($this->otherUser, $this->course, 0)['total']);
        $this->assertSame('00:01:20', MySpace::getStats($this->user, $this->otherCourse, 0)['total']);
    }

    public function testStatsDateRangeIsInclusiveOfTheEndDayAndNeedsLoginAndLogoutInside(): void
    {
        $this->access('2001-02-28 23:59:59', '2001-03-01 00:00:10'); // login before
        $this->access('2001-03-01 00:00:00', '2001-03-01 00:00:10'); // 10 s, in
        $this->access('2001-03-05 23:59:50', '2001-03-06 00:00:00'); // 10 s, logout exactly at end + 1 day: in
        $this->access('2001-03-05 23:59:50', '2001-03-06 00:00:10'); // logout after end + 1 day: out
        $this->access('2001-03-06 00:00:01', '2001-03-06 00:00:10'); // after
        $this->access('2001-03-03 10:00:00', null); // no logout: out of the range filter

        $stats = MySpace::getStats($this->user, $this->course, 0, '2001-03-01', '2001-03-05');

        $this->assertSame('00:00:20', $stats['total']);
        $this->assertSame('00:00:10.0000', $stats['avg']);
        $this->assertSame(2, $stats['times']);
    }

    public function testStatsIgnoreTheRangeWhenOnlyOneBoundIsGiven(): void
    {
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:00:10');
        $this->access('2005-03-01 10:00:00', '2005-03-01 10:00:20');

        $this->assertSame(2, MySpace::getStats($this->user, $this->course, 0, '2001-03-01', null)['times']);
        $this->assertSame(2, MySpace::getStats($this->user, $this->course, 0, null, '2001-03-01')['times']);
    }

    public function testQuotesInTheDatesAreBoundNotSpliced(): void
    {
        if (!Container::getEntityManager()->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Only MySQL reads a junk date as a zero date; the other databases refuse it.');
        }

        $this->access('2001-03-01 10:00:00', '2001-03-01 10:00:10');
        $this->access('2001-03-01 10:00:00', '2001-03-01 10:00:10', 0, $this->otherUser);

        // MySQL reads the junk start date as a zero date, so the range is wide open: only the scoping matters here
        $rows = MySpace::get_connections_to_course_by_date($this->user, $this->course, 0, "x' OR '1'='1", '2001-03-31');
        $this->assertCount(1, $rows);
        $this->assertSame(1, MySpace::getStats($this->user, $this->course, 0, "x' OR '1'='1", '2001-03-31')['times']);
    }
}
