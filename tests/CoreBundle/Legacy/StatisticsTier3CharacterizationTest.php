<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use Statistics;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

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
        return gmdate('Y-m-d H:i:s', strtotime('-'.$interval) + $seconds);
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
}
