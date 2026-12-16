<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Mobidico;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Resubscription;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tracking;
use UserGroupModel;
use UserManager;

/**
 * Pins the behaviour of the legacy SQL that was rewritten to be database-neutral (no DATE_ADD, SEC_TO_TIME,
 * REGEXP, INSERT IGNORE, multi-table DELETE, "LIMIT a, b", backticks, double-quoted literals): the results must
 * be the ones the MySQL-specific statements gave. Fixtures are tagged "psl_".
 */
final class PortableSqlLegacyTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getAdmin()->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        Container::setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        $admin = $this->getAdmin();
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function scalar(string $sql, array $params = []): int
    {
        return (int) $this->conn()->fetchOne($sql, $params);
    }

    private function newSession(string $title): int
    {
        return (int) SessionManager::create_session($title, '', '', '', '', '', '', [], 0, 1, false, null, '');
    }

    // ------------------------------------------------------------------ SessionManager::addUserRelationIfAbsent

    public function testAddUserRelationIfAbsentLinksOnceAndKeepsEachRelationTypeApart(): void
    {
        $user = $this->createUser('psl_rel')->getId();
        $sid = $this->newSession('psl_s_rel');

        $this->assertTrue(SessionManager::addUserRelationIfAbsent($sid, $user, Session::STUDENT));
        $this->assertFalse(SessionManager::addUserRelationIfAbsent($sid, $user, Session::STUDENT), 'INSERT IGNORE skipped it');
        $this->assertTrue(SessionManager::addUserRelationIfAbsent($sid, $user, Session::GENERAL_COACH), 'another relation type is another row');

        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sid, $user, Session::STUDENT]));
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sid, $user, Session::GENERAL_COACH]));
        $row = $this->conn()->fetchAssociative('SELECT duration, registered_at FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sid, $user, Session::STUDENT]);
        $this->assertSame(0, (int) $row['duration']);
        $this->assertNotNull($row['registered_at']);
    }

    #[DataProvider('untilBounds')]
    public function testInclusiveUntilBound(string $until, ?string $expected): void
    {
        $this->assertSame($expected, Tracking::getInclusiveUntilBound($until));
    }

    // ------------------------------------------------------------------ Tracking::getInclusiveUntilBound

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function untilBounds(): array
    {
        return [
            'a date becomes the next day' => ['2030-01-31', '2030-02-01'],
            'year end' => ['2030-12-31', '2031-01-01'],
            'leap day' => ['2028-02-28', '2028-02-29'],
            'a date with a time keeps its time' => ['2030-01-01 10:30:00', '2030-01-02 10:30:00'],
            'surrounding spaces are ignored' => [' 2030-01-31 ', '2030-02-01'],
            'a date that does not exist matches nothing' => ['2030-02-30', null],
            'not a date matches nothing' => ['garbage', null],
            'empty matches nothing' => ['', null],
            'another notation PHP reads is still accepted' => ['2030-01-01T10:30:00', '2030-01-02 10:30:00'],
        ];
    }

    // ------------------------------------------------------------------ total time on the platform / in courses

    private function login(int $user, string $in, string $out): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_login (login_user_id, user_ip, login_date, logout_date) VALUES (?, \'\', ?, ?)',
            [$user, $in, $out]
        );
    }

    public function testTotalUserTimeInPlatformUntilWithATimeKeepsTheTimeAndAnInvalidUntilMatchesNothing(): void
    {
        $u = $this->createUser('psl_time')->getId();
        $this->login($u, '2030-01-01 10:00:00', '2030-01-01 10:30:00');
        $this->login($u, '2030-01-02 08:00:00', '2030-01-02 09:00:15');

        // until + 1 day = 2030-01-02 12:00:00: both logouts are before it.
        $this->assertSame('01:30:15', SessionManager::getTotalUserTimeInPlatform($u, '2030-01-01 00:00:00', '2030-01-01 12:00:00'));
        // until + 1 day = 2030-01-02 08:00:00: the second logout (09:00:15) is after it.
        $this->assertSame('00:30:00', SessionManager::getTotalUserTimeInPlatform($u, '2030-01-01 00:00:00', '2030-01-01 08:00:00'));
        // DATE_ADD of something that is not a date was NULL, so nothing matched.
        $this->assertSame('00:00:00', SessionManager::getTotalUserTimeInPlatform($u, '2030-01-01', 'not a date'));
    }

    public function testTotalUserTimeInPlatformIsNotLimitedTo838HoursLikeSecToTime(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('tracking.max_time_spent_per_session_threshold', '525600');
        $u = $this->createUser('psl_long')->getId();
        // 900 hours in a single session.
        $this->login($u, '2031-01-01 00:00:00', '2031-02-07 12:00:00');

        $this->assertSame('900:00:00', SessionManager::getTotalUserTimeInPlatform($u));
    }

    public function testTimeSpentInCoursesUntilIncludesTheWholeUntilDay(): void
    {
        $u = $this->createUser('psl_course')->getId();
        $insert = 'INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip) VALUES (?, 1, ?, ?, 1, 0, \'127.0.0.1\')';
        $this->conn()->executeStatement($insert, [$u, '2030-01-01 10:00:00', '2030-01-01 10:10:00']);
        $this->conn()->executeStatement($insert, [$u, '2030-01-02 23:00:00', '2030-01-02 23:30:00']);
        $this->conn()->executeStatement($insert, [$u, '2030-01-03 00:00:00', '2030-01-03 00:00:30']);

        $this->assertEquals(2400, UserManager::getTimeSpentInCourses($u, 1, 0, '2030-01-01', '2030-01-02'), 'a logout on the until day counts');
        $this->assertEquals(600, UserManager::getTimeSpentInCourses($u, 1, 0, '2030-01-01', '2030-01-01'));
        $this->assertEquals(2430, UserManager::getTimeSpentInCourses($u, 1, 0, '2030-01-01', '2030-01-03'), 'logout 00:00:30 on 01-03 is before 01-04');
        $this->assertSame(0, UserManager::getTimeSpentInCourses($u, 1, 0, '2030-01-01', 'garbage'));
        $this->assertEquals(2430, UserManager::getTimeSpentInCourses($u, 1, 0, '2030-01-01'), 'the dates are only used when both are given');
    }

    // ------------------------------------------------------------------ Database::parse_conditions order and limit

    public function testSelectOrdersAndPagesWithThePlatformLimitSyntax(): void
    {
        $ids = [];
        foreach (['a', 'b', 'c', 'd'] as $letter) {
            $ids[] = $this->createUser('psl_page_'.$letter)->getId();
        }
        sort($ids);
        $where = ['id >= ? AND id <= ?' => [$ids[0], $ids[3]]];

        $rows = Database::select('id', 'user', ['where' => $where, 'order' => 'id asc', 'limit' => '1,2']);
        $this->assertSame([$ids[1], $ids[2]], array_map('intval', array_column($rows, 'id')), 'LIMIT 1, 2 = skip one, take two');

        $rows = Database::select('id', 'user', ['where' => $where, 'order' => 'id desc', 'limit' => '2']);
        $this->assertSame([$ids[3], $ids[2]], array_map('intval', array_column($rows, 'id')), 'a single number is the count');

        $rows = Database::select('id', 'user', ['where' => $where, 'order' => 'id']);
        $this->assertSame([$ids[3], $ids[2], $ids[1], $ids[0]], array_map('intval', array_column($rows, 'id')), 'DESC by default');

        $this->assertSame([], Database::select('id', 'user', ['where' => $where, 'order' => 'id asc', 'limit' => '0,0']), 'a count of 0 returns nothing');
    }

    // ------------------------------------------------------------------ UserGroupModel::subscribe_users_to_usergroup

    public function testUnsubscribingTheReadersOfASocialGroupRemovesTheCanonicalAndLegacyReaderRowsOnly(): void
    {
        $group = $this->createUserGroup('psl_group');
        $this->conn()->executeStatement('UPDATE usergroup SET group_type = ? WHERE id = ?', [Usergroup::SOCIAL_CLASS, $group->getId()]);
        $users = [];
        foreach ([0, 2, 1] as $relation) {
            $users[$relation] = $this->createUser('psl_ug_'.$relation)->getId();
            $this->conn()->executeStatement(
                'INSERT INTO usergroup_rel_user (usergroup_id, user_id, relation_type) VALUES (?, ?, ?)',
                [$group->getId(), $users[$relation], $relation]
            );
        }
        $this->getEntityManager()->clear();

        (new UserGroupModel())->subscribe_users_to_usergroup($group->getId(), [], true, 0);

        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM usergroup_rel_user WHERE usergroup_id = ? AND relation_type IN (0, 2)', [$group->getId()]), 'reader (0) and legacy reader (2) rows are removed');
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM usergroup_rel_user WHERE usergroup_id = ? AND user_id = ? AND relation_type = 1', [$group->getId(), $users[1]]), 'another role stays');
    }

    public function testUnsubscribingFromANormalClassRemovesTheReaderRowsAndKeepsOtherRoles(): void
    {
        $group = $this->createUserGroup('psl_class');
        $this->conn()->executeStatement('UPDATE usergroup SET group_type = ? WHERE id = ?', [Usergroup::NORMAL_CLASS, $group->getId()]);
        $users = [];
        foreach ([0, 2, 1] as $relation) {
            $users[$relation] = $this->createUser('psl_cl_'.$relation)->getId();
            $this->conn()->executeStatement(
                'INSERT INTO usergroup_rel_user (usergroup_id, user_id, relation_type) VALUES (?, ?, ?)',
                [$group->getId(), $users[$relation], $relation]
            );
        }
        $this->getEntityManager()->clear();

        // Only user 1 stays in the list: the readers (0 and the legacy 2) are the ones removed.
        (new UserGroupModel())->subscribe_users_to_usergroup($group->getId(), [$users[1]], true);

        $this->assertSame([$users[1]], array_map('intval', $this->conn()->fetchFirstColumn('SELECT user_id FROM usergroup_rel_user WHERE usergroup_id = ?', [$group->getId()])));
    }

    // ------------------------------------------------------------------ plugin Dashboard helpers

    public function testDashboardHelpersCountAndListWithQuotedIdentifiers(): void
    {
        require_once __DIR__.'/../../../public/plugin/Dashboard/dashboard_queries.php';
        $conn = $this->conn();

        $this->assertTrue(dashboard_table_exists($conn, 'user'));
        $this->assertFalse(dashboard_table_exists($conn, 'psl_no_such_table'));

        $active = $this->createUser('psl_dash_a')->getId();
        $inactive = $this->createUser('psl_dash_i')->getId();
        $conn->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$inactive]);

        $this->assertSame($this->scalar('SELECT COUNT(*) FROM user'), dashboard_count_table($conn, 'user'));
        $this->assertSame($this->scalar('SELECT COUNT(*) FROM user WHERE active = 1'), dashboard_count_table($conn, 'user', 'active = 1'));
        $this->assertSame(0, dashboard_count_table($conn, 'psl_no_such_table'));

        $rows = dashboard_fetch_rows($conn, 'user', ['id', 'username', 'active'], 'id', 2);
        $this->assertCount(2, $rows);
        $this->assertSame([$inactive, $active], array_map('intval', array_column($rows, 'id')), 'the latest rows first');
        $this->assertSame(['id', 'username', 'active'], array_keys($rows[0]));
        $this->assertSame([], dashboard_fetch_rows($conn, 'psl_no_such_table', ['id'], 'id'));
    }

    #[DataProvider('effectiveEndDates')]
    public function testResubscriptionEffectiveEndDate(?string $userEnd, ?string $sessionEnd, ?int $duration, ?string $registeredAt, ?string $expected): void
    {
        require_once __DIR__.'/../../../public/plugin/Resubscription/src/Resubscription.php';

        $this->assertSame($expected, Resubscription::effectiveEndDate($userEnd, $sessionEnd, $duration, $registeredAt));
    }

    // ------------------------------------------------------------------ plugin Resubscription

    /**
     * @return array<string, array{0: string|null, 1: string|null, 2: int|null, 3: string|null, 4: string|null}>
     */
    public static function effectiveEndDates(): array
    {
        return [
            'the end of the user wins' => ['2030-03-05 10:00:00', '2030-01-01 00:00:00', 10, '2030-02-01 00:00:00', '2030-03-05 10:00:00'],
            'then the end of the session' => [null, '2030-01-01 00:00:00', 10, '2030-02-01 00:00:00', '2030-01-01 00:00:00'],
            'then registration plus duration' => [null, null, 10, '2030-02-01 06:00:00', '2030-02-11 06:00:00'],
            'a duration of 0 is no end' => [null, null, 0, '2030-02-01 00:00:00', null],
            'no duration is no end' => [null, null, null, '2030-02-01 00:00:00', null],
            'no registration date is no end' => [null, null, 10, null, null],
            'the days cross a month' => [null, null, 30, '2030-01-15 00:00:00', '2030-02-14 00:00:00'],
        ];
    }

    /**
     * Sessions of one student that share a course with a "current" session, described as
     * [relation type, user end, session end, duration, registered at]; returns what the plugin finds.
     *
     * @param list<array{0: int, 1: string|null, 2: string|null, 3: int, 4: string}> $sessions
     */
    private function latestMatchingEnd(array $sessions, string $tag): ?string
    {
        require_once __DIR__.'/../../../public/plugin/Resubscription/src/Resubscription.php';

        $course = $this->createCourse('psl_rs_course_'.$tag)->getId();
        $student = $this->createUser('psl_rs_'.$tag)->getId();
        $current = $this->newSession('psl_rs_current_'.$tag);
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)', [$current, $course]);

        foreach ($sessions as $i => [$relation, $userEnd, $sessionEnd, $duration, $registeredAt]) {
            $sid = $this->newSession('psl_rs_'.$tag.'_'.$i);
            $this->conn()->executeStatement('UPDATE session SET access_end_date = ?, duration = ? WHERE id = ?', [$sessionEnd, $duration, $sid]);
            $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)', [$sid, $course]);
            $this->conn()->executeStatement(
                'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at, access_end_date) VALUES (?, ?, ?, 0, ?, ?)',
                [$sid, $student, $relation, $registeredAt, $userEnd]
            );
        }

        $method = new ReflectionMethod(Resubscription::class, 'findLatestMatchingCourseEndDate');

        return $method->invoke(Resubscription::create(), $student, $current);
    }

    public function testResubscriptionFindsTheLatestEndOfTheCalendarYearAndIgnoresOlderOnes(): void
    {
        $y = (int) gmdate('Y');
        $student = Session::STUDENT;

        $this->assertNull($this->latestMatchingEnd([[$student, null, ($y - 1).'-12-31 23:59:59', 0, ($y - 1).'-01-01 00:00:00']], 'old'), 'ended before 1 January');

        $this->assertSame(
            $y.'-01-01 00:00:00',
            $this->latestMatchingEnd([[$student, null, $y.'-01-01 00:00:00', 0, ($y - 1).'-01-01 00:00:00']], 'edge'),
            'an end exactly on the limit counts (>=)'
        );

        $this->assertSame(
            $y.'-02-11 00:00:00',
            $this->latestMatchingEnd([[$student, null, null, 10, $y.'-02-01 00:00:00']], 'duration'),
            'a duration session ends at registration + duration'
        );

        $this->assertSame(
            $y.'-03-05 10:00:00',
            $this->latestMatchingEnd([
                [$student, null, null, 10, $y.'-02-01 00:00:00'],
                [$student, $y.'-03-05 10:00:00', $y.'-01-10 00:00:00', 0, $y.'-01-01 00:00:00'],
                [$student, null, $y.'-02-20 00:00:00', 0, $y.'-01-01 00:00:00'],
            ], 'latest'),
            'the session that ended last is the one reported'
        );

        $this->assertNull(
            $this->latestMatchingEnd([[Session::DRH, null, $y.'-03-05 00:00:00', 0, $y.'-01-01 00:00:00']], 'drh'),
            'only the student relation counts'
        );
    }

    // ------------------------------------------------------------------ plugin Mobidico

    public function testMobidicoRemovesTheShortcutsNamedAfterItAndKeepsTheOthers(): void
    {
        require_once __DIR__.'/../../../public/plugin/Mobidico/Mobidico.php';

        $insert = 'INSERT INTO c_shortcut (title, resource_node_id, shortcut_node_id) VALUES (?, NULL, NULL)';
        foreach (['Mobidico', '  MOBIDICO tool ', 'psl_keep_me', 'Not mobidico'] as $title) {
            $this->conn()->executeStatement($insert, [$title]);
        }
        $this->getEntityManager()->clear();

        (new ReflectionMethod(Mobidico::class, 'removeInvalidCourseToolShortcuts'))->invoke(Mobidico::create());

        $left = $this->conn()->fetchFirstColumn("SELECT title FROM c_shortcut WHERE title IN ('Mobidico', '  MOBIDICO tool ', 'psl_keep_me', 'Not mobidico') ORDER BY id");
        $this->assertSame(['psl_keep_me', 'Not mobidico'], $left, 'the title begins with "mobidico" (any case, trimmed): deleted');
    }
}
