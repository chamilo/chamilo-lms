<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use ReflectionMethod;
use Statistics;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use const SORT_ASC;
use const SORT_DESC;

/**
 * Characterization of the Statistics reports that are migrated away from raw MySQL SQL (tier 3, family by family),
 * complementing StatisticsCharacterizationTest. Dates are UTC; "now"-relative rows keep a safety margin of minutes.
 */
class StatisticsTier3CharacterizationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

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
        $_GET = [];
        ChamiloSession::write('system_timezone', 'UTC');
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        $_GET = [];
        ChamiloSession::erase('system_timezone');
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function rawUser(string $tag, ?int $url = 1, string $createdAt = '2020-01-01 00:00:00'): int
    {
        $name = 'st3_'.$tag.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, \'F\', \'L\', \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', 5, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, ?, ?, \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', $createdAt, $createdAt]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (null !== $url) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)', [$url, $id]);
        }

        return $id;
    }

    private function enableMultiUrl(): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl)
             VALUES (?, 1, \'\', 1, 1, 2, 0)',
            ['http://st3-second-url.invalid/']
        );
        $this->getEntityManager()->clear();

        return (int) $this->conn()->lastInsertId();
    }

    private function rawLogin(int $userId, string $login, ?string $logout, ?int $urlId = null): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_login (login_user_id, login_date, user_ip, logout_date, access_url_id) VALUES (?, ?, \'10.1.2.3\', ?, ?)',
            [$userId, $login, $logout, $urlId]
        );
    }

    private function rawCourse(string $tag, ?int $url = 1): int
    {
        $code = 'ST3_'.strtoupper($tag).'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky,
                creation_date, subscribe, unsubscribe)
             VALUES (14, ?, ?, ?, ?, 2, \'\', 0, \'2020-01-01 00:00:00\', 1, 0)',
            ['st3_'.$tag, $code, $code, $code]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (null !== $url) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, ?)', [$id, $url]);
        }

        return $id;
    }

    private function rawLastAccess(int $userId, string $date, int $cid): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_lastaccess (access_user_id, access_date, c_id, access_tool, session_id)
             VALUES (?, ?, ?, \'st_tool\', 0)',
            [$userId, $date, $cid]
        );
    }

    private function ago(string $interval, int $seconds = 0): string
    {
        // Counted in UTC like the report: in a local zone a span that crosses a DST change shifts by one hour.
        $now = new DateTime('now', new DateTimeZone('UTC'));

        return gmdate('Y-m-d H:i:s', $now->modify('-'.$interval)->getTimestamp() + $seconds);
    }

    /**
     * @return array<string, string> label => remaining count of the "not logged in" report
     */
    private function notLoggedIn(): array
    {
        $html = Statistics::printUsersNotLoggedInStats();
        $tables = explode('<table', $html);
        $html = '<table'.end($tables);
        preg_match_all(
            '#<td style="vertical-align:top;">(.*?)</td>\s*<td style="vertical-align:middle;">.*?</td>\s*<td class="text-end" style="vertical-align:top;">(.*?)</td>#s',
            $html,
            $m
        );
        $rows = [];
        foreach ($m[1] as $i => $label) {
            $rows[trim(strip_tags($label))] = str_replace('.', '', trim($m[2][$i]));
        }

        return $rows;
    }

    // ------------------------------------------------- family 4: not logged in

    public function testNotLoggedInPeriodBoundariesAreInclusive(): void
    {
        $before = $this->notLoggedIn();
        $total = (int) $before[get_lang('Never connected')];
        $u = [];
        for ($i = 0; $i < 6; ++$i) {
            $u[$i] = $this->rawUser('nb'.$i);
        }
        $total += 6;
        // just inside / just outside each window (a 2 minute margin makes the test independent of the run time)
        $this->rawLogin($u[0], $this->ago('1 day', 120), null);   // inside the day
        $this->rawLogin($u[1], $this->ago('1 day', -120), null);  // outside the day, inside the week
        $this->rawLogin($u[2], $this->ago('7 days', -120), null); // outside the week, inside 31 days
        $this->rawLogin($u[3], $this->ago('31 days', -120), null); // outside 31 days, inside 6 months
        $this->rawLogin($u[4], $this->ago('6 months', -120), null); // outside 6 months, but connected once
        $this->rawLogin($u[5], $this->ago('6 months', 120), null);  // inside 6 months

        $rows = $this->notLoggedIn();
        $this->assertSame(
            [
                get_lang('This day') => (string) ($total - 1),
                get_lang('In the last 7 days') => (string) ($total - 2),
                get_lang('In the last 31 days') => (string) ($total - 3),
                \sprintf(get_lang('Last %d months'), 6) => (string) ($total - 5),
                get_lang('Never connected') => (string) ($total - 6),
            ],
            $rows
        );
    }

    public function testNotLoggedInIsScopedToTheCurrentUrlWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $mine = $this->rawUser('nm1', 1);
        $theirs = $this->rawUser('nm2', $second);
        $base = $this->notLoggedIn();
        $this->rawLogin($mine, $this->ago('1 day', 3600), null);
        $this->rawLogin($theirs, $this->ago('1 day', 3600), null);
        // a login of my user recorded under another URL does not count either
        $this->rawLogin($this->rawUser('nm3', 1), $this->ago('1 day', 3600), null, $second);
        $this->rawUser('nm4', 1);

        $rows = $this->notLoggedIn();
        // countUsers() is scoped too: +2 users of the URL (nm3, nm4) ... and only nm1's login counts
        $this->assertSame((int) $base[get_lang('This day')] + 2 - 1, (int) $rows[get_lang('This day')]);
        $this->assertSame((int) $base[get_lang('Never connected')] + 2 - 1, (int) $rows[get_lang('Never connected')]);
    }

    // ----------------------------------------- family 7: new user registrations

    /**
     * The expected values come from the raw MySQL statement the report used before the migration.
     */
    public function testNewUserRegistrationsMatchTheOriginalGroupBySql(): void
    {
        foreach (['2012-03-01 00:00:00', '2012-03-01 23:59:59', '2012-03-02 00:00:00', '2012-03-04 08:00:00', '2012-03-10 10:00:00', '2012-03-03 23:00:00'] as $i => $at) {
            $this->rawUser('nr'.$i, 1, $at);
        }

        foreach ([
            ['2012-03-01 00:00:00', '2012-03-05 00:00:00'],
            ['2012-03-01', '2012-03-02'],      // date-only bounds: the end day counts from its midnight only
            ['2012-03-02 00:00:00', '2012-03-02 00:00:00'],
            ['2012-04-01 00:00:00', '2012-04-02 00:00:00'],
        ] as [$from, $to]) {
            $expected = $this->conn()->fetchAllAssociative(
                "SELECT DATE_FORMAT(created_at, '%Y-%m-%d') AS reg_date, COUNT(*) AS user_count
                 FROM user WHERE created_at BETWEEN ? AND ? GROUP BY reg_date ORDER BY reg_date",
                [$from, $to]
            );
            $expected = array_map(static fn (array $r): array => ['date' => $r['reg_date'], 'count' => (int) $r['user_count']], $expected);
            $this->assertSame($expected, Statistics::getNewUserRegistrations($from, $to), "$from - $to");
        }
        $this->assertSame(
            [['date' => '2012-03-01', 'count' => 2], ['date' => '2012-03-02', 'count' => 1], ['date' => '2012-03-03', 'count' => 1], ['date' => '2012-03-04', 'count' => 1]],
            Statistics::getNewUserRegistrations('2012-03-01 00:00:00', '2012-03-05 00:00:00')
        );
    }

    // ------------------------------------------ family 8: sessions by duration

    public function testSessionsByDurationNegativeLengthFallsInTheFirstBucketAndBoundsAreInclusive(): void
    {
        $u = $this->rawUser('sn');
        $this->rawLogin($u, '2012-08-10 10:00:00', '2012-08-10 09:00:00'); // logout before login: -3600 s
        $this->rawLogin($u, '2012-08-10 00:00:00', '2012-08-10 00:10:01'); // login at the lower bound: 601 s
        $this->rawLogin($u, '2012-08-11 10:00:00', '2012-08-11 23:59:59'); // logout at the upper bound: 50399 s
        $this->rawLogin($u, '2012-08-11 10:00:00', '2012-08-12 00:00:00'); // logout after the upper bound
        $this->rawLogin($u, '2012-08-09 23:59:59', '2012-08-10 10:00:00'); // login before the lower bound

        $this->assertSame(
            ['0' => 1, '5' => 0, '10' => 1, '15' => 0, '30' => 0, '60' => 1],
            Statistics::getSessionsByDuration('2012-08-10', '2012-08-11')
        );
    }

    public function testSessionsByDurationIgnoresLoginsRecordedUnderAnotherUrlWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $u = $this->rawUser('sm', 1);
        $this->rawLogin($u, '2012-08-10 10:00:00', '2012-08-10 10:20:00', 1);
        $this->rawLogin($u, '2012-08-10 10:00:00', '2012-08-10 10:20:00', null);
        $this->rawLogin($u, '2012-08-10 10:00:00', '2012-08-10 10:20:00', $second);

        $this->assertSame(2, Statistics::getSessionsByDuration('2012-08-10', '2012-08-10')['15']);
    }

    // ---------------------------------------- family 5: courses not accessed

    /**
     * @return array<int, string> course id => hidden access date, in the order the table lists them
     */
    private function courseLastVisit(array $get): array
    {
        $_GET = $get + ['report' => 'courselastvisit'];
        $html = Statistics::printCourseLastVisit();
        $_GET = [];
        preg_match_all('#/course/(\d+)/home.*?<span style="display:none;">([^<]*)</span>#s', $html, $m);

        return array_combine($m[1], $m[2]) ?: [];
    }

    public function testCourseLastVisitListsCoursesNotAccessedForNDays(): void
    {
        $u = $this->rawUser('cl');
        $old = $this->rawCourse('clold');
        $recent = $this->rawCourse('clrecent');
        $edge = $this->rawCourse('cledge');
        $justIn = $this->rawCourse('cljustin');
        $this->rawLastAccess($u, '2001-02-03 04:05:06', $old);
        $this->rawLastAccess($u, gmdate('Y-m-d H:i:s'), $recent);
        // DATEDIFF counts whole calendar days: 10 days ago at 23:59:59 is already "10 days"
        $this->rawLastAccess($u, gmdate('Y-m-d', strtotime('-10 days')).' 23:59:59', $edge);
        $this->rawLastAccess($u, gmdate('Y-m-d', strtotime('-9 days')).' 00:00:00', $justIn);

        $rows = $this->courseLastVisit(['date_diff' => '10']);
        $this->assertSame('2001-02-03 04:05:06', $rows[$old]);
        $this->assertArrayHasKey($edge, $rows);
        $this->assertArrayNotHasKey($recent, $rows);
        $this->assertArrayNotHasKey($justIn, $rows);
    }

    /**
     * The sortable table re-orders the rows it receives, so the SQL ordering is only observable through paging:
     * one row per page, in the order of the query.
     *
     * @param int[] $keep
     *
     * @return int[]
     */
    private function courseLastVisitQueryOrder(array $get, array $keep): array
    {
        $order = [];
        for ($page = 1; $page <= 60; ++$page) {
            $rows = $this->courseLastVisit($get + ['date_diff' => '5000', 'per_page' => '1', 'page_nr' => (string) $page]);
            if ([] === $rows) {
                break;
            }
            $order[] = (int) array_key_first($rows);
        }

        return array_values(array_intersect($order, $keep));
    }

    public function testCourseLastVisitSortingFollowsTheColumnAndDirectionOfTheQuery(): void
    {
        $u = $this->rawUser('cs');
        $a = $this->rawCourse('csa');
        $b = $this->rawCourse('csb');
        $c = $this->rawCourse('csc');
        $this->rawLastAccess($u, '2001-01-03 00:00:00', $a);
        $this->rawLastAccess($u, '2001-01-01 00:00:00', $b);
        $this->rawLastAccess($u, '2001-01-02 00:00:00', $c);
        $keep = [$a, $b, $c];

        $this->assertSame([$a, $b, $c], $this->courseLastVisitQueryOrder(['column' => '0'], $keep), 'default: c_id ascending');
        $this->assertSame([$c, $b, $a], $this->courseLastVisitQueryOrder(['column' => '1', 'direction' => (string) SORT_DESC], $keep));
        $this->assertSame([$b, $c, $a], $this->courseLastVisitQueryOrder(['column' => '2', 'direction' => (string) SORT_ASC], $keep));
        $this->assertSame([$a, $c, $b], $this->courseLastVisitQueryOrder(['column' => '2', 'direction' => (string) SORT_DESC], $keep));
        $this->assertSame([$a, $b, $c], $this->courseLastVisitQueryOrder(['column' => '0', 'direction' => '99'], $keep), 'an unknown direction is ascending');
    }

    public function testCourseLastVisitIsScopedToTheCoursesOfTheCurrentUrlWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $u = $this->rawUser('cu');
        $mine = $this->rawCourse('cumine', 1);
        $theirs = $this->rawCourse('cutheirs', $second);
        $this->rawLastAccess($u, '2001-01-01 00:00:00', $mine);
        $this->rawLastAccess($u, '2001-01-01 00:00:00', $theirs);

        $rows = $this->courseLastVisit(['date_diff' => '10']);
        $this->assertArrayHasKey($mine, $rows);
        $this->assertArrayNotHasKey($theirs, $rows);
    }

    public function testCourseLastVisitIgnoresAccessRowsWithoutACourseAndUsesTheLatestAccess(): void
    {
        $u = $this->rawUser('cz');
        $this->rawLastAccess($u, '2001-01-01 00:00:00', 0);
        $course = $this->rawCourse('cz');
        $this->rawLastAccess($u, '2001-01-01 00:00:00', $course);
        $this->rawLastAccess($u, '2001-01-05 00:00:00', $course);

        $rows = $this->courseLastVisit(['date_diff' => '10', 'per_page' => '1000']);
        $this->assertArrayNotHasKey(0, $rows);
        // the legacy query returned an arbitrary access_date of the course; it is now its latest one
        $this->assertSame('2001-01-05 00:00:00', $rows[$course]);
    }

    public function testCourseLastVisitPagesTheOrderedList(): void
    {
        $u = $this->rawUser('cp');
        $ids = [];
        for ($i = 0; $i < 3; ++$i) {
            $ids[$i] = $this->rawCourse('cp'.$i);
            $this->rawLastAccess($u, '2001-01-0'.($i + 1).' 00:00:00', $ids[$i]);
        }
        $get = ['date_diff' => '5000', 'column' => '2', 'direction' => (string) SORT_DESC];
        $all = array_keys($this->courseLastVisit($get + ['per_page' => '1000']));
        $this->assertGreaterThanOrEqual(3, \count($all));
        $this->assertSame(
            [$all[1]],
            array_keys($this->courseLastVisit($get + ['per_page' => '1', 'page_nr' => '2'])),
            'page 2 of 1 row is the second row of the whole list'
        );
        $this->assertSame([], $this->courseLastVisit($get + ['per_page' => '1', 'page_nr' => '9999']));
    }

    // ------------------------------- family 3: recent logins by session duration

    /**
     * @return array<string, string> period label (without its date span) => number
     */
    private function recentLoginRows(string $html): array
    {
        $tables = explode('<table', $html);
        $html = '<table'.end($tables);
        preg_match_all(
            '#<td style="vertical-align:top;">(.*?)</td>\s*<td style="vertical-align:middle;">.*?</td>\s*<td class="text-end" style="vertical-align:top;">(.*?)</td>#s',
            $html,
            $m
        );
        $rows = [];
        foreach ($m[1] as $i => $label) {
            $rows[trim((string) preg_replace('#\s*\[.*$#s', '', strip_tags($label)))] = trim($m[2][$i]);
        }

        return $rows;
    }

    private function todayAt(string $time): string
    {
        return gmdate('Y-m-d').' '.$time;
    }

    public function testRecentLoginStatsAreScopedToTheCurrentUrlWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $mine = $this->rawUser('rm1', 1);
        $theirs = $this->rawUser('rm2', $second);
        $this->rawLogin($mine, $this->todayAt('00:00:01'), $this->todayAt('00:10:01'));
        $this->rawLogin($mine, $this->todayAt('00:00:02'), $this->todayAt('00:20:02'), $second); // recorded under another URL
        $this->rawLogin($mine, $this->todayAt('00:00:03'), $this->todayAt('00:20:03'), 1);
        $this->rawLogin($theirs, $this->todayAt('00:00:04'), $this->todayAt('00:20:04'));

        $this->assertSame(['2', '2', '2', '2'], array_values($this->recentLoginRows(Statistics::printRecentLoginStats(false, 0))));
        $this->assertSame(['1', '1', '1', '1'], array_values($this->recentLoginRows(Statistics::printRecentLoginStats(true, 0))));
        // 15 minutes minimum: only the 20 minute session of my user under my URL
        $this->assertSame(['1', '1', '1', '1'], array_values($this->recentLoginRows(Statistics::printRecentLoginStats(false, 15))));

        $today = gmdate('m-d');
        $this->assertSame(2, (int) Statistics::getRecentLoginStats(false, 0)[$today]);
        $this->assertSame(1, (int) Statistics::getRecentLoginStats(false, 15)[$today]);
        $this->assertSame(1, (int) Statistics::getRecentLoginStats(true, 0)[$today]);
    }

    public function testRecentLoginStatsDurationThresholdIsStrictAndNeedsALogout(): void
    {
        $u = $this->rawUser('rd');
        $this->rawLogin($u, $this->todayAt('00:00:01'), $this->todayAt('00:05:01')); // exactly 300 s
        $this->rawLogin($u, $this->todayAt('00:00:02'), $this->todayAt('00:05:03')); // 301 s
        $this->rawLogin($u, $this->todayAt('00:00:03'), null);
        $this->rawLogin($u, $this->todayAt('00:00:04'), $this->todayAt('00:00:04')); // zero length

        $today = gmdate('m-d');
        $this->assertSame(['2', '2', '2', '2'], array_values($this->recentLoginRows(Statistics::printRecentLoginStats(false, 0))));
        $this->assertSame(['1', '1', '1', '1'], array_values($this->recentLoginRows(Statistics::printRecentLoginStats(false, 5))));
        $this->assertSame(2, (int) Statistics::getRecentLoginStats(false, 0)[$today]);
        $this->assertSame(1, (int) Statistics::getRecentLoginStats(false, 5)[$today]);
        $this->assertSame(0, (int) Statistics::getRecentLoginStats(false, 6)[$today]);
    }

    public function testRecentLoginPeriodsIncludeBothEndsOfTheirDayRange(): void
    {
        $u = $this->rawUser('re');
        $day = static fn (int $ago, string $time): string => gmdate('Y-m-d', strtotime("-$ago days")).' '.$time;
        $this->rawLogin($u, $day(0, '23:59:59'), gmdate('Y-m-d', strtotime('+1 day')).' 00:10:00'); // last second of today
        $this->rawLogin($u, $day(2, '00:00:00'), $day(2, '00:10:00')); // first second of the 2-day period
        $this->rawLogin($u, $day(3, '23:59:59'), $day(2, '00:10:00')); // one second before it

        // "today" is [today 00:00:00, today 23:59:59]; the 2-day period is [today - 2 days 00:00:00, today 23:59:59]
        $this->assertSame(['1', '2', '3'], array_values($this->recentLoginRows(Statistics::printRecentLoginStats(false, 0, [1, 2]))));
    }

    // ------------------------------------- family 2: logins by month/hour/day

    /**
     * @return array{0: array<string, string>, 1: array<string, string>} the "last logins" rows (empty for the month
     *                                                                   report) and the "all logins" rows
     */
    private function loginStatTables(string $type): array
    {
        $tables = explode('<table', Statistics::printLoginStats($type));
        array_shift($tables);
        $parse = static function (string $table): array {
            preg_match_all(
                '#<td style="vertical-align:top;">(.*?)</td>\s*<td style="vertical-align:middle;">.*?</td>\s*<td class="text-end" style="vertical-align:top;">(.*?)</td>#s',
                '<table'.$table,
                $m
            );
            $rows = [];
            foreach ($m[1] as $i => $label) {
                $rows[trim(strip_tags($label))] = trim($m[2][$i]);
            }

            return $rows;
        };

        return 2 === \count($tables) ? [$parse($tables[0]), $parse($tables[1])] : [[], $parse($tables[0])];
    }

    public function testLoginStatsLastPeriodIsStrictlyAfterNowMinusOneDayOrWeek(): void
    {
        $u = $this->rawUser('ls');
        // the hour report keeps the last day, the weekday report the last week; a 2 minute margin around each edge
        $this->rawLogin($u, gmdate('Y-m-d H:i:s', strtotime('-1 day') + 120), null);  // 'H' of that time: in
        $this->rawLogin($u, gmdate('Y-m-d H:i:s', strtotime('-1 day') - 120), null);  // out of the last day
        $this->rawLogin($u, gmdate('Y-m-d H:i:s', strtotime('-7 days') + 120), null); // in the last week
        $this->rawLogin($u, gmdate('Y-m-d H:i:s', strtotime('-7 days') - 120), null); // out of the last week

        [$lastHours, $allHours] = $this->loginStatTables('hour');
        $this->assertSame(4, array_sum(array_map('intval', $allHours)));
        $this->assertSame(1, array_sum(array_map('intval', $lastHours)));

        [$lastDays, $allDays] = $this->loginStatTables('day');
        $this->assertSame(4, array_sum(array_map('intval', $allDays)));
        $this->assertSame(3, array_sum(array_map('intval', $lastDays)));
    }

    public function testLoginStatsAreScopedToTheCurrentUrlForEveryReportWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $mine = $this->rawUser('lsm1', 1);
        $theirs = $this->rawUser('lsm2', $second);
        // The logins of 2002 are counted by hour of the day, and so is the one of an hour ago: they must not share
        // the hour, or the test fails for the hour of the day in which "an hour ago" is the hour of the old logins.
        $recent = gmdate('Y-m-d H:i:s', strtotime('-1 hour'));
        $hour = '09' === substr($recent, 11, 2) ? '14' : '09';
        $this->rawLogin($mine, '2002-03-05 '.$hour.':05:00', null, 1);
        $this->rawLogin($mine, '2002-03-05 '.$hour.':06:00', null, null);
        $this->rawLogin($mine, '2002-03-05 '.$hour.':07:00', null, $second); // my user, recorded under another URL
        $this->rawLogin($theirs, '2002-03-05 '.$hour.':08:00', null);
        $this->rawLogin($mine, $recent, null);
        $this->rawLogin($theirs, $recent, null);

        $months = api_get_months_long();
        [, $all] = $this->loginStatTables('month');
        $this->assertSame(2, (int) $all['2002 '.$months[2]]);
        [$last, $all] = $this->loginStatTables('hour');
        $this->assertSame(2, (int) $all[$hour]);
        $this->assertSame(1, array_sum(array_map('intval', $last)));
        [$last, $all] = $this->loginStatTables('day');
        $this->assertSame(3, array_sum(array_map('intval', $all)));
        $this->assertSame(1, array_sum(array_map('intval', $last)));
    }

    public function testLoginStatsOrderingOfEachReport(): void
    {
        $u = $this->rawUser('lo');
        // 2002-03-04 is a Monday, 2002-03-10 a Sunday; hours 23, 02, 10
        $this->rawLogin($u, '2002-03-04 23:10:00', null);
        $this->rawLogin($u, '2002-03-10 02:10:00', null);
        $this->rawLogin($u, '2002-02-27 10:10:00', null);

        $months = api_get_months_long();
        [, $all] = $this->loginStatTables('month');
        $this->assertSame(['2002 '.$months[2], '2002 '.$months[1]], \array_slice(array_keys($all), -2), 'most recent month first');
        [, $all] = $this->loginStatTables('hour');
        $this->assertSame(['02', '10', '23'], array_map('strval', \array_slice(array_keys($all), -3)));
        $days = api_get_week_days_long();
        [, $all] = $this->loginStatTables('day');
        $this->assertSame([$days[0], $days[1], $days[3]], \array_slice(array_keys($all), -3), 'Sunday (0), Monday (1), Wednesday (3)');
    }

    // ------------------------------------------- family 9: users with a picture

    private function setPicture(int $userId, ?string $uri, int $active = 1): void
    {
        $this->conn()->executeStatement('UPDATE user SET picture_uri = ?, active = ? WHERE id = ?', [$uri, $active, $userId]);
    }

    /**
     * @return array{0: int, 1: int} [without picture, with picture]
     */
    private function pictureCounts(): array
    {
        $html = Statistics::printUserPicturesStats();
        preg_match_all(
            '#<td style="vertical-align:top;">(.*?)</td>\s*<td style="vertical-align:middle;">.*?</td>\s*<td class="text-end" style="vertical-align:top;">(.*?)</td>#s',
            $html,
            $m
        );
        $rows = [];
        foreach ($m[1] as $i => $label) {
            $rows[trim(strip_tags($label))] = (int) str_replace('.', '', trim($m[2][$i]));
        }

        return [$rows[get_lang('No')], $rows[get_lang('Yes')]];
    }

    public function testUserPicturesCountsEveryNonDeletedStatusAndRejectsEmptyPictures(): void
    {
        [$no, $yes] = $this->pictureCounts();
        $this->setPicture($this->rawUser('up1'), 'a.png');                   // with
        $this->setPicture($this->rawUser('up2'), ' ');                       // PINNED: a blank value is equal to '' under the PAD SPACE collation: no picture
        $this->setPicture($this->rawUser('up3'), '');                        // without
        $this->setPicture($this->rawUser('up4'), null);                      // without
        $this->setPicture($this->rawUser('up5'), 'b.png', 0);                // inactive: still counted
        $this->setPicture($this->rawUser('up6'), null, -1);                  // inactive automatically: counted, no picture
        $this->setPicture($this->rawUser('up7'), 'c.png', -2);               // soft-deleted: ignored
        $this->setPicture($this->rawUser('up8'), null, -2);                  // soft-deleted: ignored

        // Oracle does not pad a blank to compare it with '' (and '' is NULL there): the blank value is a picture.
        $oracle = $this->conn()->getDatabasePlatform() instanceof OraclePlatform;
        $this->assertSame([$no + ($oracle ? 3 : 4), $yes + ($oracle ? 3 : 2)], $this->pictureCounts());
    }

    public function testUserPicturesIgnoresUsersWithoutTheCurrentUrlWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        [$no, $yes] = $this->pictureCounts();
        $this->setPicture($this->rawUser('upm1', 1), 'a.png');
        $this->setPicture($this->rawUser('upm2', $second), 'a.png');
        $this->setPicture($this->rawUser('upm3', null), 'a.png');          // in no URL at all
        $this->setPicture($this->rawUser('upm4', 1), null);

        $this->assertSame([$no + 1, $yes + 1], $this->pictureCounts());
    }

    // -------------------------------------------- family 6: time per user

    /**
     * @return array<int, array<string, mixed>> rows of getLoginsByDate() by user id
     */
    private function loginsByUser(string $from, string $to): array
    {
        $byId = [];
        foreach (Statistics::getLoginsByDate($from, $to) as $row) {
            $byId[(int) $row['id']] = $row;
        }

        return $byId;
    }

    public function testLoginsByDateCapsEachSessionAndIgnoresNegativeOnes(): void
    {
        $max = SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $a = $this->rawUser('tl1');
        $b = $this->rawUser('tl2');
        $this->rawLogin($a, '2012-06-01 00:00:00', gmdate('Y-m-d H:i:s', strtotime('2012-06-01 00:00:00 UTC') + $max + 5000)); // capped
        $this->rawLogin($a, '2012-06-02 00:00:00', '2012-06-02 00:01:00'); // 60
        $this->rawLogin($b, '2012-06-03 10:00:00', '2012-06-03 09:00:00'); // negative: 0
        $this->rawLogin($b, '2012-06-03 10:00:00', '2012-06-03 10:00:00'); // zero

        $rows = $this->loginsByUser('2012-06-01', '2012-06-30');
        $this->assertSame((string) ($max + 60), (string) $rows[$a]['time_count']);
        $this->assertSame('0', (string) $rows[$b]['time_count']);
        $this->assertSame(['id', 'firstname', 'lastname', 'username', 'time_count'], array_keys($rows[$a]));
        $this->assertSame([$a, $b], array_map('intval', array_column(Statistics::getLoginsByDate('2012-06-01', '2012-06-30'), 'id')), 'ordered by user id');
    }

    public function testLoginsByDateInMultiUrlNeedsTheUserInTheUrlAndTheLoginRowOfTheUrlOrWithoutOne(): void
    {
        $second = $this->enableMultiUrl();
        $mine = $this->rawUser('tlm1', 1);
        $theirs = $this->rawUser('tlm2', $second);
        $this->rawLogin($mine, '2012-06-01 10:00:00', '2012-06-01 10:01:00', 1);        // 60
        $this->rawLogin($mine, '2012-06-01 11:00:00', '2012-06-01 11:02:00', null);     // 120: row without URL counts
        $this->rawLogin($mine, '2012-06-01 12:00:00', '2012-06-01 12:04:00', $second);  // recorded under another URL
        $this->rawLogin($theirs, '2012-06-01 10:00:00', '2012-06-01 10:01:00', 1);

        $rows = $this->loginsByUser('2012-06-01', '2012-06-01');
        $this->assertSame([$mine], array_keys($rows));
        $this->assertSame('180', (string) $rows[$mine]['time_count']);
    }

    public function testLoginsByDateRangeUsesTheWholeLastDay(): void
    {
        $a = $this->rawUser('tlr');
        $this->rawLogin($a, '2012-06-30 23:59:59', '2012-06-30 23:59:59');
        $this->rawLogin($a, '2012-07-01 00:00:00', '2012-07-01 00:01:00');
        $this->rawLogin($a, '2012-05-31 23:59:59', '2012-06-01 00:01:00');

        $this->assertSame([$a], array_keys($this->loginsByUser('2012-06-01', '2012-06-30')));
        $this->assertSame([], $this->loginsByUser('2012-08-01', '2012-08-02'));
        $this->assertSame('0', (string) $this->loginsByUser('2012-06-30', '2012-06-30')[$a]['time_count']);
    }

    // ------------------------------------------------------------- activity log (family 1)

    private function rawDefault(int $userId, string $date, string $event, string $value, ?int $cid = null, ?int $sid = null, string $valueType = 'st3_vt'): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_default (default_user_id, c_id, default_date, default_event_type, default_value_type, default_value, session_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, $cid, $date, $event, $valueType, $value, $sid]
        );
    }

    public function testActivityLogIsScopedToTheCurrentUrlAndSkipsSoftDeletedUsersWhenMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $mine = $this->rawUser('al1');
        $other = $this->rawUser('al2', $second);
        $gone = $this->rawUser('al3');
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$gone]);
        $this->rawDefault($mine, '2020-05-01 10:00:00', 'st3_ev_mine', 'v_mine');
        $this->rawDefault($other, '2020-05-02 10:00:00', 'st3_ev_other', 'v_other');
        $this->rawDefault($gone, '2020-05-03 10:00:00', 'st3_ev_gone', 'v_gone');
        $_GET['keyword'] = 'st3_ev_';

        $this->assertSame(1, Statistics::getNumberOfActivities());
        $this->assertSame(['st3_ev_mine'], array_column(Statistics::getActivitiesData(0, 10, 0, 'DESC'), 0));
    }

    public function testActivityLogKeywordIsBoundNotSpliced(): void
    {
        $u = $this->rawUser('alk');
        $this->rawDefault($u, '2020-05-01 10:00:00', 'st3_ev_k', "it's 100% \\ ok");
        $this->rawDefault($u, '2020-05-02 10:00:00', 'st3_ev_k', 'plain');

        $_GET['keyword'] = "it's";
        $this->assertSame(1, Statistics::getNumberOfActivities());
        $this->assertSame(["it's 100% \\ ok"], array_column(Statistics::getActivitiesData(0, 10, 0, 'DESC'), 2));

        $_GET['keyword'] = "x' OR '1'='1";
        $this->assertSame(0, Statistics::getNumberOfActivities());

        // '%' is not escaped (legacy): it stays a LIKE wildcard.
        $_GET['keyword'] = 'st3_ev_%';
        $this->assertSame(2, Statistics::getNumberOfActivities());

        // The count honours a present-but-empty keyword (matches everything), the data query ignores it: same rows.
        $_GET['keyword'] = '';
        $total = Statistics::getNumberOfActivities();
        $this->assertCount($total > 100 ? 100 : $total, Statistics::getActivitiesData(0, 100, 0, 'DESC'));
    }

    public function testActivityLogSortColumnsDirectionsAndPaging(): void
    {
        $a = $this->rawUser('als1');
        $b = $this->rawUser('als2');
        $this->rawDefault($a, '2020-05-01 10:00:00', 'st3_s_b', 'v_c', 12, 1, 'vt_c');
        $this->rawDefault($b, '2020-05-02 10:00:00', 'st3_s_c', 'v_a', 11, 3, 'vt_a');
        $this->rawDefault($a, '2020-05-03 10:00:00', 'st3_s_a', 'v_b', 13, 2, 'vt_b');
        $_GET['keyword'] = 'st3_s_';

        $events = static fn (array $rows): array => array_map(static fn (array $r): string => strip_tags((string) $r[0]), $rows);
        $cases = [
            // column => [ASC order, DESC order] of the events
            1 => [['st3_s_c', 'st3_s_a', 'st3_s_b'], ['st3_s_b', 'st3_s_a', 'st3_s_c']],
            2 => [['st3_s_c', 'st3_s_a', 'st3_s_b'], ['st3_s_b', 'st3_s_a', 'st3_s_c']],
            3 => [['st3_s_c', 'st3_s_b', 'st3_s_a'], ['st3_s_a', 'st3_s_b', 'st3_s_c']],
            4 => [['st3_s_b', 'st3_s_a', 'st3_s_c'], ['st3_s_c', 'st3_s_a', 'st3_s_b']],
            7 => [['st3_s_b', 'st3_s_c', 'st3_s_a'], ['st3_s_a', 'st3_s_c', 'st3_s_b']],
        ];
        foreach ($cases as $column => [$asc, $desc]) {
            $this->assertSame($asc, $events(Statistics::getActivitiesData(0, 10, $column, 'ASC')), "col$column ASC");
            $this->assertSame($desc, $events(Statistics::getActivitiesData(0, 10, $column, 'DESC')), "col$column DESC");
        }
        // col5 = username, col6 = user id: make the lowest id the highest username so the two columns differ
        $this->conn()->executeStatement('UPDATE user SET username = ? WHERE id = ?', ['zz_st3_'.$a, $a]);
        $byId = $events(Statistics::getActivitiesData(0, 10, 6, 'DESC'));
        $this->assertSame('st3_s_c', $byId[0], 'col6 DESC: the user with the highest id first');
        $byName = $events(Statistics::getActivitiesData(0, 10, 5, 'DESC'));
        $this->assertContains($byName[0], ['st3_s_a', 'st3_s_b'], 'col5 DESC: the highest username first');
        $this->assertSame('st3_s_c', $events(Statistics::getActivitiesData(0, 10, 5, 'ASC'))[0], 'col5 ASC: the lowest username first');

        $this->assertSame(['st3_s_a', 'st3_s_c', 'st3_s_b'], $events(Statistics::getActivitiesData(0, 10, 0, 'ASC')), 'column 0 and an unknown column: newest first whatever the direction');
        $this->assertSame(['st3_s_a', 'st3_s_c', 'st3_s_b'], $events(Statistics::getActivitiesData(0, 10, 9, 'ASC')));
        $this->assertSame(['st3_s_c'], $events(Statistics::getActivitiesData(1, 1, 7, 'DESC')));
        $this->assertSame(['st3_s_b'], $events(Statistics::getActivitiesData(2, 5, 7, 'DESC')));
        $this->assertSame([], Statistics::getActivitiesData(3, 5, 7, 'DESC'));
    }

    public function testActivityLogDataFiltersByCourseAndSession(): void
    {
        $u = $this->rawUser('alc');
        $this->rawDefault($u, '2020-05-01 10:00:00', 'st3_c_a', 'v', 21, 0);
        $this->rawDefault($u, '2020-05-02 10:00:00', 'st3_c_b', 'v', 21, 9);
        $this->rawDefault($u, '2020-05-03 10:00:00', 'st3_c_c', 'v', 21, null);
        $this->rawDefault($u, '2020-05-04 10:00:00', 'st3_c_d', 'v', 22, 0);
        $_GET['keyword'] = 'st3_c_';

        $events = static fn (array $rows): array => array_column($rows, 0);
        $this->assertSame(['st3_c_c', 'st3_c_a'], $events(Statistics::getActivitiesData(0, 10, 7, 'DESC', 21, 0)), 'session 0 also takes NULL');
        $this->assertSame(['st3_c_b'], $events(Statistics::getActivitiesData(0, 10, 7, 'DESC', 21, 9)));
        $this->assertSame(['st3_c_d'], $events(Statistics::getActivitiesData(0, 10, 7, 'DESC', 22, 0)));
        $this->assertSame([], Statistics::getActivitiesData(0, 10, 7, 'DESC', 21, 8));
        $this->assertCount(4, Statistics::getActivitiesData(0, 10, 7, 'DESC', [], 5), 'no course: the session is ignored');
    }

    // ------------------------------------------------------------- duplicate users (family 10)

    private function rawUserWith(string $tag, array $columns, ?int $url = 1): int
    {
        $id = $this->rawUser($tag, $url);
        foreach ($columns as $column => $value) {
            $this->conn()->executeStatement('UPDATE user SET '.$column.' = ? WHERE id = ?', [$value, $id]);
        }

        return $id;
    }

    private function rawExtraValue(int $fieldId, int $userId, ?string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_values (field_id, field_value, item_id, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
            [$fieldId, $value, $userId]
        );
    }

    private function userExtraFieldId(): int
    {
        return (int) $this->conn()->fetchOne('SELECT id FROM extra_field WHERE item_type = 1 ORDER BY id LIMIT 1');
    }

    public function testDuplicateGroupByNameIsScopedToTheUrlAndKeepsSingleUsersOut(): void
    {
        $second = $this->enableMultiUrl();
        $a = $this->rawUserWith('dn1', ['firstname' => 'Zed', 'lastname' => 'St3Twin']);
        $b = $this->rawUserWith('dn2', ['firstname' => 'ZED ', 'lastname' => ' st3twin']);
        $this->rawUserWith('dn3', ['firstname' => 'Zed', 'lastname' => 'St3Twin'], $second);
        $c = $this->rawUserWith('dn4', ['firstname' => 'Zed', 'lastname' => 'St3Twin', 'active' => 0]);
        $this->rawUserWith('dn5', ['firstname' => 'Zed', 'lastname' => 'St3Twin', 'active' => -2]);

        $this->assertSame([$a, $b, $c], Statistics::getDuplicateUserGroupUserIds('name', $a), 'other URL and soft-deleted excluded, inactive kept');
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('name', $this->rawUserWith('dn6', ['firstname' => 'Zed', 'lastname' => 'St3Twin'], $second)), 'target in another URL');
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('name', $this->rawUserWith('dn7', ['firstname' => 'Zed', 'lastname' => 'St3Twin', 'active' => -2])), 'soft-deleted target');
        // one name empty, the other not: still a name
        $x = $this->rawUserWith('dn8', ['firstname' => '', 'lastname' => 'St3Only']);
        $y = $this->rawUserWith('dn9', ['firstname' => '  ', 'lastname' => 'ST3ONLY']);
        $this->assertSame([$x, $y], Statistics::getDuplicateUserGroupUserIds('name', $y));
    }

    public function testDuplicateGroupByExtraFieldRulesAndScope(): void
    {
        $second = $this->enableMultiUrl();
        $field = $this->userExtraFieldId();
        $this->assertGreaterThan(0, $field);
        $a = $this->rawUser('dx1');
        $b = $this->rawUser('dx2');
        $other = $this->rawUser('dx3', $second);
        $gone = $this->rawUserWith('dx4', ['active' => -2]);
        $blank = $this->rawUser('dx5');
        $none = $this->rawUser('dx6');
        $this->rawExtraValue($field, $a, 'St3-Val');
        $this->rawExtraValue($field, $b, '  st3-VAL');
        $this->rawExtraValue($field, $other, 'st3-val');
        $this->rawExtraValue($field, $gone, 'st3-val');
        $this->rawExtraValue($field, $blank, '   ');
        $otherField = (int) $this->conn()->fetchOne('SELECT id FROM extra_field WHERE item_type = 1 AND id <> ? ORDER BY id LIMIT 1', [$field]);
        $this->assertGreaterThan(0, $otherField);
        $this->rawExtraValue($otherField, $none, 'st3-val');

        $this->assertSame([$a, $b], Statistics::getDuplicateUserGroupUserIds('extra', $b, $field));
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('extra', $other, $field), 'target in another URL');
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('extra', $gone, $field), 'soft-deleted target');
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('extra', $blank, $field), 'blank value never groups');
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('extra', $none, $field), 'no value for this field');
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('extra', $a, -3));
    }

    public function testDuplicateGroupByEmailIsCaseAndWhitespaceInsensitiveInMultiUrl(): void
    {
        $second = $this->enableMultiUrl();
        $a = $this->rawUserWith('de1', ['email' => 'St3.Mail@Example.com']);
        $b = $this->rawUserWith('de2', ['email' => ' st3.mail@example.com']);
        $this->rawUserWith('de3', ['email' => 'st3.mail@example.com'], $second);
        $this->assertSame([$a, $b], Statistics::getDuplicateUserGroupUserIds('email', $a));
    }

    /**
     * @return list<array{int, string}> [user id, keep marker] of each row, in order
     */
    private function duplicatesByName(): array
    {
        $method = new ReflectionMethod(Statistics::class, 'getDuplicatedUsersByName');
        $rows = $method->invoke(null, [], 'tok');

        return array_map(static function (array $row): array {
            preg_match('/user_id=(\d+)/', (string) $row[0], $m);

            return [(int) $m[1], str_contains((string) $row[0], 'KEEP') ? 'keep' : ''];
        }, $rows);
    }

    public function testDuplicatedUsersByNameReportGroupsOrdersAndScopes(): void
    {
        $second = $this->enableMultiUrl();
        $old = $this->rawUserWith('dr1', ['firstname' => 'St3Bea', 'lastname' => 'St3Zz', 'created_at' => '2019-01-01 00:00:00']);
        $young = $this->rawUserWith('dr2', ['firstname' => 'st3bea', 'lastname' => 'ST3ZZ', 'created_at' => '2021-01-01 00:00:00']);
        $this->rawUserWith('dr3', ['firstname' => 'St3Bea', 'lastname' => 'St3Zz'], $second);
        $this->rawUserWith('dr4', ['firstname' => 'St3Bea', 'lastname' => 'St3Zz', 'active' => -2]);
        $alone = $this->rawUserWith('dr5', ['firstname' => 'St3Solo', 'lastname' => 'St3Aa']);
        $p = $this->rawUserWith('dr6', ['firstname' => 'St3Pat', 'lastname' => 'St3Aa', 'created_at' => '2020-01-01 00:00:00']);
        $q = $this->rawUserWith('dr7', ['firstname' => 'St3Pat', 'lastname' => 'St3Aa', 'created_at' => '2020-01-01 00:00:00']);

        $rows = array_values(array_filter(
            $this->duplicatesByName(),
            static fn (array $r): bool => \in_array($r[0], [$old, $young, $alone, $p, $q], true)
        ));

        $this->assertSame(
            [[$p, 'keep'], [$q, ''], [$old, 'keep'], [$young, '']],
            $rows,
            'groups ordered by lastname then firstname; inside a group oldest first, id as tie-breaker; the first is KEEP; single users, other URL and soft-deleted never listed'
        );
    }
}
