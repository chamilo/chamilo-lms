<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\UuidV4;
use Tracking;

/**
 * Wave 5 characterization (part C7) of the Tracking methods that cap each recorded login / course access with
 * SessionTimeLimit: get_time_spent_on_the_platform(), getTotalTimeSpentOnThePlatform(), get_time_spent_on_the_course()
 * and getTotalTimeSpentInCourses().
 *
 * What the existing tests do not pin and this one does: the cap itself (default 6 hours, or the minutes of the
 * tracking.max_time_spent_per_session_threshold setting) on every one of the four methods, the rolling 7 / 30 days
 * windows, and the multi-URL scoping (a user outside the current URL, the other URL's logins, the NULL logins).
 * Fixtures use the "c7" prefix; rows are raw prepared statements rolled back by DAMA.
 */
final class TrackingTier3C7CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const COURSE = 1;
    private const SETTING = 'max_time_spent_per_session_threshold';

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new Session(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/mySpace/index.php');
        $request->setSession($httpSession);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
        Database::setManager($container->get('doctrine')->getManager());
    }

    // ------------------------------------------------------------------
    // get_time_spent_on_the_platform
    // ------------------------------------------------------------------

    public function testPlatformTimeIsCappedAtSixHoursByDefault(): void
    {
        $this->clearCap();
        $u = $this->user();
        $this->login($u, '1999-03-01 00:00:00', '1999-03-01 10:00:00');
        $this->login($u, '1999-03-02 10:00:00', '1999-03-02 10:00:30');

        $this->assertEquals(
            21600 + 30,
            Tracking::get_time_spent_on_the_platform($u, 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00')
        );
    }

    public function testPlatformTimeCapsEachLoginAtTheConfiguredMinutes(): void
    {
        $this->setCapMinutes(1);
        $u = $this->user();
        $o = $this->user();
        $this->login($u, '1999-03-01 10:00:00', '1999-03-01 10:10:00');
        $this->login($u, '1999-03-02 10:00:00', '1999-03-02 10:00:30');
        $this->login($o, '1999-03-02 10:00:00', '1999-03-02 10:05:00');
        // An inverted login (logout before login) is clamped to 0 and a zero-length one adds nothing.
        $this->login($u, '1999-03-03 10:00:00', '1999-03-03 09:00:00');
        $this->login($u, '1999-03-04 10:00:00', '1999-03-04 10:00:00');

        $this->assertEquals(
            60 + 30,
            Tracking::get_time_spent_on_the_platform($u, 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00')
        );
        // The two-user form caps every row of every user.
        $this->assertEquals(
            60 + 30 + 60,
            Tracking::get_time_spent_on_the_platform([$u, $o], 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00')
        );
    }

    public function testPlatformTimeRecordsCarryTheCappedDuration(): void
    {
        $this->setCapMinutes(1);
        $u = $this->user();
        $this->login($u, '1999-03-01 10:00:00', '1999-03-01 10:10:00');
        $this->login($u, '1999-03-02 10:00:00', '1999-03-02 10:00:30');
        $this->login($u, '1999-03-03 10:00:00', null);

        $records = Tracking::get_time_spent_on_the_platform($u, 'wide', '1999-03-01 00:00:00', '1999-03-31 00:00:00', true);

        // PINNED TYPES: the sums come back as numeric strings, the per-row durations as integers.
        $this->assertSame($this->isOracle() ? 90 : '90', Tracking::get_time_spent_on_the_platform($u, 'wide', '1999-03-01 00:00:00', '1999-03-31 00:00:00'));
        $this->assertCount(3, $records);
        $this->assertSame(['1999-03-01 10:00:00', '1999-03-02 10:00:00', '1999-03-03 10:00:00'], array_column($records, 'login_date'));
        $this->assertSame(60, $records[0]['diff']);
        $this->assertSame(30, $records[1]['diff']);
        $this->assertNull($records[2]['diff']);
    }

    public function testPlatformTimeRollingWindowsOnlyCountLoginsInsideThem(): void
    {
        $this->clearCap();
        $u = $this->user();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->login($u, $now->modify('-2 days')->format('Y-m-d H:i:s'), $now->modify('-2 days +10 minutes')->format('Y-m-d H:i:s'));
        $this->login($u, $now->modify('-20 days')->format('Y-m-d H:i:s'), $now->modify('-20 days +5 minutes')->format('Y-m-d H:i:s'));
        $this->login($u, $now->modify('-40 days')->format('Y-m-d H:i:s'), $now->modify('-40 days +1 minute')->format('Y-m-d H:i:s'));

        $this->assertEquals(600, Tracking::get_time_spent_on_the_platform($u, 'last_7_days'));
        $this->assertEquals(900, Tracking::get_time_spent_on_the_platform($u, 'last_30_days'));
        // The default filter is the 7 days window.
        $this->assertEquals(600, Tracking::get_time_spent_on_the_platform($u));
        $this->assertSame(0, Tracking::get_time_spent_on_the_platform($this->user(), 'last_30_days'));
    }

    public function testPlatformTimeOnAMultiUrlPlatformKeepsThisUrlAndTheUnattributedLogins(): void
    {
        $this->setCapMinutes(5);
        $other = $this->otherUrl();
        $current = $this->currentUrlId();
        $inCurrent = $this->user();
        $onlyOther = $this->user();
        $this->joinUrl($inCurrent, $current);
        $this->joinUrl($onlyOther, $other);
        $this->joinUrl($inCurrent, $other);

        $this->login($inCurrent, '1999-03-01 10:00:00', '1999-03-01 10:01:00', null);
        $this->login($inCurrent, '1999-03-02 10:00:00', '1999-03-02 10:02:00', $current);
        $this->login($inCurrent, '1999-03-03 10:00:00', '1999-03-03 10:03:00', $other);
        $this->login($onlyOther, '1999-03-02 10:00:00', '1999-03-02 10:02:00', $current);

        $this->assertEquals(
            60 + 120,
            Tracking::get_time_spent_on_the_platform($inCurrent, 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00')
        );
        // The user is not registered in the current URL: nothing, whatever the login says.
        $this->assertSame(
            0,
            Tracking::get_time_spent_on_the_platform($onlyOther, 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00')
        );
        // Several users: only the one of this URL contributes.
        $this->assertEquals(
            180,
            Tracking::get_time_spent_on_the_platform([$inCurrent, $onlyOther], 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00')
        );
        // Records mode goes through the same scope and the cap (5 minutes here).
        $records = Tracking::get_time_spent_on_the_platform($inCurrent, 'custom', '1999-03-01 00:00:00', '1999-03-31 00:00:00', true);
        $this->assertSame(['1999-03-01 10:00:00', '1999-03-02 10:00:00'], array_column($records, 'login_date'));
        $this->assertEquals([60, 120], array_map('intval', array_column($records, 'diff')));
    }

    // ------------------------------------------------------------------
    // getTotalTimeSpentOnThePlatform
    // ------------------------------------------------------------------

    public function testTotalPlatformTimeIsCappedPerLoginAndSumsEveryUser(): void
    {
        $this->setCapMinutes(1);
        $from = '1998-06-01 00:00:00';
        $to = '1998-06-30 23:59:59';
        $this->assertSame(0, Tracking::getTotalTimeSpentOnThePlatform($from, $to));
        $a = $this->user();
        $b = $this->user();
        $this->login($a, '1998-06-01 10:00:00', '1998-06-01 10:10:00');
        $this->login($b, '1998-06-02 10:00:00', '1998-06-02 10:00:20');
        // Partly outside the window: ignored.
        $this->login($a, '1998-05-31 23:59:00', '1998-06-01 00:30:00');
        // Open login: no duration.
        $this->login($a, '1998-06-03 10:00:00', null);

        $this->assertSame($this->isOracle() ? 80 : '80', Tracking::getTotalTimeSpentOnThePlatform($from, $to));
    }

    public function testTotalPlatformTimeDefaultCapAndNoDatesSpanEveryRow(): void
    {
        $this->clearCap();
        $before = (int) Tracking::getTotalTimeSpentOnThePlatform();
        $u = $this->user();
        $this->login($u, '1998-06-01 00:00:00', '1998-06-01 12:00:00');

        $this->assertSame(21600, (int) Tracking::getTotalTimeSpentOnThePlatform() - $before);
        $this->assertSame(
            21600,
            (int) Tracking::getTotalTimeSpentOnThePlatform('1998-06-01 00:00:00', '1998-06-01 23:59:59')
        );
    }

    public function testTotalPlatformTimeOnAMultiUrlPlatformKeepsThisUrlAndTheUnattributedLogins(): void
    {
        $this->setCapMinutes(5);
        $from = '1998-07-01 00:00:00';
        $to = '1998-07-31 23:59:59';
        $other = $this->otherUrl();
        $current = $this->currentUrlId();
        $a = $this->user();
        $b = $this->user();
        $this->joinUrl($a, $current);
        $this->joinUrl($a, $other);
        $this->joinUrl($b, $other);

        $this->login($a, '1998-07-01 10:00:00', '1998-07-01 10:01:00', null);
        $this->login($a, '1998-07-02 10:00:00', '1998-07-02 10:02:00', $current);
        $this->login($a, '1998-07-03 10:00:00', '1998-07-03 10:04:00', $other);
        $this->login($b, '1998-07-02 10:00:00', '1998-07-02 10:03:00', $current);

        $this->assertSame(180, (int) Tracking::getTotalTimeSpentOnThePlatform($from, $to));
        $this->assertSame(0, (int) Tracking::getTotalTimeSpentOnThePlatform('1998-08-01 00:00:00', '1998-08-31 00:00:00'));
    }

    // ------------------------------------------------------------------
    // get_time_spent_on_the_course
    // ------------------------------------------------------------------

    public function testCourseTimeCapsEachAccessAtTheConfiguredMinutes(): void
    {
        $this->setCapMinutes(1);
        $a = $this->user();
        $b = $this->user();
        $this->access($a, '1999-04-01 10:00:00', '1999-04-01 10:30:00');
        $this->access($a, '1999-04-02 10:00:00', '1999-04-02 10:00:20');
        $this->access($a, '1999-04-03 10:00:00', '1999-04-03 10:00:00');
        $this->access($a, '1999-04-04 10:00:00', '1999-04-04 09:00:00');
        $this->access($a, '1999-04-05 10:00:00', '1999-04-05 10:05:00', 777);
        $this->access($b, '1999-04-06 10:00:00', '1999-04-06 10:00:10');

        $this->assertEquals(80, Tracking::get_time_spent_on_the_course($a, self::COURSE, 0));
        $this->assertEquals(60, Tracking::get_time_spent_on_the_course($a, self::COURSE, 777));
        $this->assertEquals(140, Tracking::get_time_spent_on_the_course($a, self::COURSE, -1));
        $this->assertEquals(90, Tracking::get_time_spent_on_the_course([$a, $b], self::COURSE, 0));
        // Another course: nothing.
        $this->assertSame(0, Tracking::get_time_spent_on_the_course($a, 2, 0));
    }

    public function testCourseTimeIsCappedAtSixHoursByDefault(): void
    {
        $this->clearCap();
        $a = $this->user();
        $this->access($a, '1999-04-01 00:00:00', '1999-04-01 10:00:00');
        $this->access($a, '1999-04-02 10:00:00', '1999-04-02 10:00:20');

        $this->assertEquals(21600 + 20, Tracking::get_time_spent_on_the_course($a, self::COURSE, 0));
    }

    // ------------------------------------------------------------------
    // getTotalTimeSpentInCourses
    // ------------------------------------------------------------------

    public function testTotalCourseTimeUsesTheSettingCapWhenNoHoursAreGiven(): void
    {
        // 60 minutes cap: the three accesses add 1h + 1h + 30 min = 2h30 -> 2.
        $this->setCapMinutes(60);
        $from = '1997-04-01 00:00:00';
        $to = '1997-04-30 23:59:59';
        $a = $this->user();
        $this->access($a, '1997-04-02 08:00:00', '1997-04-02 18:00:00');
        $this->access($a, '1997-04-03 08:00:00', '1997-04-03 12:00:00');
        $this->access($a, '1997-04-04 08:00:00', '1997-04-04 08:30:00');

        $this->assertSame(2, Tracking::getTotalTimeSpentInCourses($from, $to));
        // The explicit hours replace the setting: 2h + 2h + 30 min = 4h30 -> 4.
        $this->assertSame(4, Tracking::getTotalTimeSpentInCourses($from, $to, 2));
        // Zero hours cap everything to nothing.
        $this->assertSame(0, Tracking::getTotalTimeSpentInCourses($from, $to, 0));
    }

    public function testTotalCourseTimeOnAMultiUrlPlatformKeepsTheUsersOfThisUrl(): void
    {
        $this->setCapMinutes(600);
        $from = '1997-05-01 00:00:00';
        $to = '1997-05-31 23:59:59';
        $other = $this->otherUrl();
        $current = $this->currentUrlId();
        $a = $this->user();
        $b = $this->user();
        $c = $this->user();
        $this->joinUrl($a, $current);
        $this->joinUrl($b, $other);
        $this->joinUrl($c, $current);
        $this->joinUrl($c, $other);
        $this->access($a, '1997-05-02 08:00:00', '1997-05-02 10:00:00');
        $this->access($b, '1997-05-02 08:00:00', '1997-05-02 11:00:00');
        $this->access($c, '1997-05-02 08:00:00', '1997-05-02 09:30:00');

        // 2h + 1h30 (b belongs to the other URL only) = 3h30 -> 3; counting b it would be 6.
        $this->assertSame(3, Tracking::getTotalTimeSpentInCourses($from, $to));
    }

    // ------------------------------------------------------------------
    // getAverageStudentScore
    // ------------------------------------------------------------------

    public function testAverageScoreFiltersByLearningPathAndByStudents(): void
    {
        $a = $this->user();
        $b = $this->user();
        $lp1 = $this->lp();
        $lp2 = $this->lp();
        $item1 = $this->lpItem($lp1, 'sco', 10);
        $item2 = $this->lpItem($lp2, 'quiz', 20);
        // A 'document' item never counts.
        $doc = $this->lpItem($lp1, 'document', 100);
        foreach ([[$a, 5, 20], [$b, 9, 10]] as [$user, $score1, $score2]) {
            $v1 = $this->lpView($user, $lp1, null);
            $this->lpItemView($item1, $v1, $score1);
            $this->lpItemView($doc, $v1, 100);
            $this->lpItemView($item2, $this->lpView($user, $lp2, null), $score2);
        }
        $code = api_get_course_info_by_id(self::COURSE)['code'];

        $this->assertEqualsWithDelta(50.0, Tracking::getAverageStudentScore($a, $code, [$lp1]), 0.0001);
        $this->assertEqualsWithDelta(100.0, Tracking::getAverageStudentScore($a, $code, [$lp2]), 0.0001);
        // No LP filter: both LPs, (5 + 20) / (10 + 20).
        $this->assertEqualsWithDelta(83.3333, Tracking::getAverageStudentScore($a, $code), 0.001);
        $this->assertEqualsWithDelta(83.3333, Tracking::getAverageStudentScore($a, $code, [$lp1, $lp2]), 0.001);
        // Several students add up: (5 + 9) / (10 + 10).
        $this->assertEqualsWithDelta(70.0, Tracking::getAverageStudentScore([$a, $b], $code, [$lp1]), 0.0001);
        $this->assertEqualsWithDelta(90.0, Tracking::getAverageStudentScore($b, $code, [$lp1]), 0.0001);
        // Nobody, or nothing tracked in the LP.
        $this->assertSame(0, Tracking::getAverageStudentScore($this->user(), $code, [$lp1]));
        $this->assertSame(0, Tracking::getAverageStudentScore($a, $code, [$this->lp()]));
    }

    public function testAverageScoreSessionFilterAndTheNullSafeGroupingOfTheBestAttempt(): void
    {
        $u = $this->user();
        $lp = $this->lp();
        $item = $this->lpItem($lp, 'sco', 10);
        $code = api_get_course_info_by_id(self::COURSE)['code'];
        $s1 = $this->session();
        $s2 = $this->session();
        // Three views of the same item: no session (NULL) and two sessions. The best attempt is chosen inside each
        // session group, NULL being a group of its own (the null-safe comparison), so all three count.
        $this->lpItemView($item, $this->lpView($u, $lp, null), 3);
        $this->lpItemView($item, $this->lpView($u, $lp, $s1), 9);
        $this->lpItemView($item, $this->lpView($u, $lp, $s2), 6);

        $this->assertEqualsWithDelta(90.0, Tracking::getAverageStudentScore($u, $code, [$lp], $s1), 0.0001);
        $this->assertEqualsWithDelta(60.0, Tracking::getAverageStudentScore($u, $code, [$lp], $s2), 0.0001);
        // 0 = "not filtered": every view, (3 + 9 + 6) / 30.
        $this->assertEqualsWithDelta(60.0, Tracking::getAverageStudentScore($u, $code, [$lp], 0), 0.0001);
        $this->assertSame(0, Tracking::getAverageStudentScore($u, $code, [$lp], $s2 + 1000));
    }

    public function testAverageScoreBestAttemptPicksTheLatestWhenScoresTie(): void
    {
        $u = $this->user();
        $lp = $this->lp();
        $item = $this->lpItem($lp, 'sco', 10);
        $view = $this->lpView($u, $lp, null);
        $this->lpItemView($item, $view, 7, 1);
        $this->lpItemView($item, $view, 7, 3);
        $this->lpItemView($item, $view, 2, 5);

        // One value for the item: the best score (7), never the sum of the tries.
        $this->assertEqualsWithDelta(70.0, Tracking::getAverageStudentScore($u, api_get_course_info_by_id(self::COURSE)['code'], [$lp]), 0.0001);
    }

    // ------------------------------------------------------------------
    // getCourseLpFinalizationDate
    // ------------------------------------------------------------------

    public function testLpFinalizationDateIsTheLatestCompletedFinalItemOfTheUserInTheSession(): void
    {
        $u = $this->user();
        $other = $this->user();
        $session = $this->session();
        $lp = $this->lp();
        $final = $this->lpItem($lp, TOOL_LP_FINAL_ITEM, 0);
        $doc = $this->lpItem($lp, 'document', 0);
        // The Unix time is rendered in UTC, whatever the time zone of the database session.
        $ts = 1000000000;
        $format = static fn (int $t): string => gmdate('Y-m-d H:i:s', $t);

        $view = $this->lpView($u, $lp, $session);
        $this->finalItemView($final, $view, $ts - 5000, 'completed');
        $this->finalItemView($final, $view, $ts, 'completed');
        // Later but not completed, not a final item, another user: all ignored.
        $this->finalItemView($final, $view, $ts + 9000, 'incomplete');
        $this->finalItemView($doc, $view, $ts + 9000, 'completed');
        $this->finalItemView($final, $this->lpView($other, $lp, $session), $ts + 9000, 'completed');
        // The same user outside the session (NULL) has its own, later, date.
        $this->finalItemView($final, $this->lpView($u, $lp, null), $ts + 500, 'completed');

        $this->assertSame($format($ts), Tracking::getCourseLpFinalizationDate($u, self::COURSE, $session, false));
        $this->assertSame($format($ts + 500), Tracking::getCourseLpFinalizationDate($u, self::COURSE, 0, false));
        $this->assertFalse(Tracking::getCourseLpFinalizationDate($u, self::COURSE, $session + 1000, false));
        $this->assertFalse(Tracking::getCourseLpFinalizationDate($u, self::COURSE + 1000, $session, false));
        $this->assertFalse(Tracking::getCourseLpFinalizationDate($this->user(), self::COURSE, $session, false));
        $this->assertNotFalse(Tracking::getCourseLpFinalizationDate($u, self::COURSE, $session, true));
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function user(): int
    {
        $name = 'c7_'.(++$this->seq).'_'.substr(md5((string) microtime(true)), 0, 6);
        $this->conn->executeStatement(
            "INSERT INTO user (username, username_canonical, locale, password, timezone, email, email_canonical,
                locked, expired, credentials_expired, salt, roles, status, active, uuid, created_at, updated_at,
                firstname, lastname)
             VALUES (?, ?, 'en_US', 'x', 'UTC', ?, ?, 0, 0, 0, 'x', '[]', 5, 1, ?,
                '2001-01-01 00:00:00', '2001-01-01 00:00:00', ?, 'c7')",
            [$name, $name, $name.'@example.com', $name.'@example.com', UuidV4::v4()->toBinary(), $name]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function session(): int
    {
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status) VALUES (?, 0, 0, 0, 1, 0)',
            ['c7_session_'.(++$this->seq)]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function lp(): int
    {
        $this->conn->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme, author,
                prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users, created_on, modified_on)
             VALUES (1, 'c7_lp', '', 0, '', '', '', 0, '', '', 0, 0, 0, 0, 0, 0, '2001-01-01 00:00:00', '2001-01-01 00:00:00')"
        );

        return (int) $this->conn->lastInsertId();
    }

    private function lpItem(int $lpId, string $type, int $maxScore): int
    {
        $this->conn->executeStatement(
            "INSERT INTO c_lp_item (lp_id, title, item_type, ref, path, min_score, max_score, display_order, launch_data, lvl)
             VALUES (?, 'c7_item', ?, '', '', 0, ?, 1, '', 1)",
            [$lpId, $type, $maxScore]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function lpView(int $userId, int $lpId, ?int $sessionId): int
    {
        $this->conn->executeStatement(
            'INSERT INTO c_lp_view (user_id, lp_id, c_id, session_id, view_count, last_item, progress) VALUES (?, ?, ?, ?, 1, 0, 50)',
            [$userId, $lpId, self::COURSE, $sessionId]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function lpItemView(int $itemId, int $viewId, float $score, int $viewCount = 1): void
    {
        $this->conn->executeStatement(
            "INSERT INTO c_lp_item_view (lp_item_id, lp_view_id, view_count, start_time, total_time, score, status)
             VALUES (?, ?, ?, 1000000, 10, ?, 'completed')",
            [$itemId, $viewId, $viewCount, $score]
        );
    }

    private function finalItemView(int $itemId, int $viewId, int $start, string $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO c_lp_item_view (lp_item_id, lp_view_id, view_count, start_time, total_time, score, status)
             VALUES (?, ?, 1, ?, 0, 0, ?)',
            [$itemId, $viewId, $start, $status]
        );
    }

    private function login(int $userId, string $in, ?string $out, ?int $urlId = null): void
    {
        $this->conn->executeStatement(
            "INSERT INTO track_e_login (login_user_id, login_date, user_ip, logout_date, access_url_id)
             VALUES (?, ?, '127.0.0.1', ?, ?)",
            [$userId, $in, $out, $urlId]
        );
    }

    private function access(int $userId, string $in, ?string $out, int $sessionId = 0): void
    {
        $this->conn->executeStatement(
            "INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip)
             VALUES (?, ?, ?, ?, 1, ?, '127.0.0.1')",
            [$userId, self::COURSE, $in, $out, $sessionId]
        );
    }

    private function clearCap(): void
    {
        $this->conn->executeStatement('DELETE FROM settings WHERE variable = ?', [self::SETTING]);
    }

    private function setCapMinutes(int $minutes): void
    {
        $this->clearCap();
        $this->conn->executeStatement(
            "INSERT INTO settings (access_url, variable, subkey, type, category, selected_value, title, comment, scope, subkeytext, access_url_locked, access_url_changeable, confidential)
             VALUES (1, ?, NULL, 'text', 'tracking', ?, 'c7', 'c7', NULL, NULL, 0, 0, 0)",
            [self::SETTING, (string) $minutes]
        );
    }

    /**
     * A second access URL makes the platform multi-URL; returns its id.
     */
    private function otherUrl(): int
    {
        $creator = (int) $this->conn->fetchOne('SELECT id FROM user ORDER BY id LIMIT 1');
        $this->conn->executeStatement(
            "INSERT INTO access_url (lft, lvl, rgt, url, description, active, created_by, is_login_only)
             VALUES (1, 0, 2, ?, 'c7', 1, ?, 0)",
            ['http://c7-other-'.(++$this->seq).'.example.org/', $creator]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function currentUrlId(): int
    {
        return (int) Container::getAccessUrlUtil()->getCurrent()->getId();
    }

    private function joinUrl(int $userId, int $urlId): void
    {
        $this->conn->executeStatement(
            'INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)',
            [$urlId, $userId]
        );
    }
}
