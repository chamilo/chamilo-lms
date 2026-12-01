<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * Characterization of UserManager::getUsersFollowedByUser() (all relationship types, status filters, pagination,
 * orderings, active / keyword / last-connection filters, access-URL scope) and of
 * UserManager::get_info_gradebook_certificate().
 *
 * The expectations were recorded on the former raw-SQL implementation and must survive its migration to DQL.
 */
class UserManagerFollowedUsersTier3CharacterizationTest extends AbstractApiTest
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
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function fresh(): void
    {
        $this->getEntityManager()->clear();
    }

    private function rawUser(string $suffix, int $status = 5, string $first = '', string $last = ''): int
    {
        $name = 'fu_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', ?, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', '' !== $first ? $first : 'First'.$suffix, '' !== $last ? $last : 'Last'.$suffix, $status]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);

        return $id;
    }

    private function link(int $followed, int $follower, int $type): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
            [$followed, $follower, $type]
        );
    }

    private function rawSession(string $title, ?string $start = null, ?string $end = null, bool $url = true): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status,
                access_start_date, access_end_date, duration, session_category_id, position)
             VALUES (?, 0, 0, 0, 1, 0, ?, ?, NULL, NULL, 0)',
            ['fu_'.$title, $start, $end]
        );
        $id = (int) $this->conn()->lastInsertId();
        if ($url) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function sessionUser(int $sid, int $uid, int $relationType): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at)
             VALUES (?, ?, ?, 0, \'2020-01-01 00:00:00\')',
            [$sid, $uid, $relationType]
        );
    }

    private function sessionCourseUser(int $sid, int $cid, int $uid, int $status): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (user_id, session_id, c_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$uid, $sid, $cid, $status]
        );
    }

    private function courseUser(int $uid, int $cid, int $status): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, relation_type, status, is_tutor, sort, user_course_cat, legal_agreement, progress)
             VALUES (?, ?, 0, ?, 0, 0, 0, 0, 0)',
            [$uid, $cid, $status]
        );
    }

    private function ids(array $list): array
    {
        $ids = array_map('intval', array_keys($list));
        sort($ids);

        return $ids;
    }

    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    // ----------------------------------------------------------- relation types

    public function testStudentBossAndHrmRequestSeeOnlyTheirOwnRelationType(): void
    {
        $me = $this->rawUser('rt');
        $boss = $this->rawUser('rtb');
        $s1 = $this->rawUser('rts1');
        $s2 = $this->rawUser('rts2');
        $s3 = $this->rawUser('rts3');
        $this->link($s1, $me, UserRelUser::USER_RELATION_TYPE_BOSS);
        $this->link($s2, $me, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
        $this->link($s3, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->link($s3, $boss, UserRelUser::USER_RELATION_TYPE_BOSS);

        $this->assertSame([$s1], $this->ids(UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, STUDENT_BOSS)));
        $this->assertSame([$s2], $this->ids(UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, HRM_REQUEST)));
        $this->assertSame([$s3], $this->ids(UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, DRH)));
        // Without a status the friend filter is absent: any user holding any relation row (to anybody) is returned.
        $any = $this->ids(UserManager::getUsersFollowedByUser($me));
        foreach ([$s1, $s2, $s3] as $id) {
            $this->assertContains($id, $any);
        }
        $this->assertNotContains($me, $any);
        $this->assertNotContains($boss, $any);
    }

    public function testRowShapeKeyedByUserIdAndOnlyIdMode(): void
    {
        $me = $this->rawUser('sh');
        $s1 = $this->rawUser('shs1');
        $this->link($s1, $me, UserRelUser::USER_RELATION_TYPE_RRHH);

        $rows = UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, DRH);
        $this->assertSame([$s1], array_keys($rows));
        $this->assertSame(
            ['user_id', 'username', 'lastname', 'firstname', 'email'],
            array_values(array_filter(array_keys($rows[$s1]), 'is_string'))
        );
        $this->assertEquals($s1, $rows[$s1]['user_id']);
        $this->assertSame('Lastshs1', $rows[$s1]['lastname']);

        $only = UserManager::getUsersFollowedByUser($me, null, true, false, false, null, null, null, null, null, null, DRH);
        $this->assertSame([$s1], array_keys($only));
        $this->assertSame(['user_id'], array_values(array_filter(array_keys($only[$s1]), 'is_string')));
    }

    public function testUserStatusActiveAndLastConnectionFilters(): void
    {
        $me = $this->rawUser('fl');
        $stud = $this->rawUser('fls', STUDENT);
        $teach = $this->rawUser('flt', COURSEMANAGER);
        $inactive = $this->rawUser('fli', STUDENT);
        $never = $this->rawUser('fln', STUDENT);
        foreach ([$stud, $teach, $inactive, $never] as $id) {
            $this->link($id, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        }
        $this->conn()->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$inactive]);
        $this->conn()->executeStatement('UPDATE user SET last_login = ? WHERE id IN (?, ?)', ['2020-01-01 00:00:00', $stud, $teach]);
        $this->conn()->executeStatement('UPDATE user SET last_login = ? WHERE id = ?', ['2099-01-01 00:00:00', $inactive]);

        $call = fn ($userStatus, $active = null, $last = null) => $this->ids(
            UserManager::getUsersFollowedByUser($me, $userStatus, false, false, false, null, null, null, null, $active, $last, DRH)
        );

        $this->assertSame($this->sorted([$stud, $teach, $inactive, $never]), $call(null));
        $this->assertSame($this->sorted([$stud, $inactive, $never]), $call(STUDENT));
        $this->assertSame([$teach], $call(COURSEMANAGER));
        $this->assertSame($this->sorted([$stud, $teach, $never]), $call(null, 1));
        $this->assertSame([$inactive], $call(null, 0));
        // last_login <= date, or never connected.
        $this->assertSame($this->sorted([$stud, $teach, $never]), $call(null, null, '2030-01-01 00:00:00'));
        $this->assertSame([$never], $call(null, null, '2010-01-01 00:00:00'));
    }

    public function testKeywordMatchesAnyFieldAndFullNameInBothOrders(): void
    {
        $me = $this->rawUser('kw');
        $a = $this->rawUser('kwa', 5, 'Zelda', 'Quillfeather');
        $b = $this->rawUser('kwb', 5, 'Other', 'Person');
        $this->link($a, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->link($b, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->conn()->executeStatement('UPDATE user SET official_code = ? WHERE id = ?', ['FUOFF77', $b]);

        $k = fn (string $kw) => $this->ids(UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, DRH, $kw));

        $this->assertSame([$a], $k('Zelda'));
        $this->assertSame([$a], $k('quillfea'));
        $this->assertSame([$a], $k('Zelda Quill'), 'firstname + lastname');
        $this->assertSame([$a], $k('Quillfeather Zelda'), 'lastname + firstname');
        $this->assertSame([$a], $k('Zel Quil'), 'parts joined by a wildcard');
        $this->assertSame([$b], $k('FUOFF77'), 'official code');
        $this->assertSame([$b], $k($this->conn()->fetchOne('SELECT username FROM user WHERE id = ?', [$b])));
        $this->assertSame([], $k('nomatchatall'));
        $this->assertSame([$a], $k("  Zelda  "), 'trimmed');
        $this->assertSame([], $k("Zelda'; DROP TABLE user; --"));
    }

    public function testKeywordMatchesUsernameAndAddressIndependentlyOfTheNames(): void
    {
        $me = $this->rawUser('kx');
        $byUsername = $this->rawUser('kxa', 5, 'Aaa', 'Bbb');
        $byAddress = $this->rawUser('kxb', 5, 'Ccc', 'Ddd');
        $byLastFirstParts = $this->rawUser('kxc', 5, 'Zelda', 'Quillfeather');
        foreach ([$byUsername, $byAddress, $byLastFirstParts] as $id) {
            $this->link($id, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        }
        $this->conn()->executeStatement("UPDATE user SET username = 'fuuniqueusr77', email = 'x1@host.invalid' WHERE id = ?", [$byUsername]);
        $this->conn()->executeStatement("UPDATE user SET username = 'fuplain88', email = 'fumailbox99@host.invalid' WHERE id = ?", [$byAddress]);

        $k = fn (string $kw) => $this->ids(UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, DRH, $kw));

        $this->assertSame([$byUsername], $k('uniqueusr'));
        $this->assertSame([$byAddress], $k('mailbox99'));
        $this->assertSame([$byLastFirstParts], $k('Quill Zel'), 'wildcard parts also match lastname then firstname');
    }

    public function testOrderingPaginationAndCount(): void
    {
        $me = $this->rawUser('op');
        // Creation order x1 < x2 < x3; every sortable column gives a different order.
        $x1 = $this->rawUser('opa', 5, 'Dora', 'Baker');
        $x2 = $this->rawUser('opb', 5, 'Carl', 'Cole');
        $x3 = $this->rawUser('opc', 5, 'Bert', 'Adams');
        foreach ([$x1, $x2, $x3] as $id) {
            $this->link($id, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        }
        $this->conn()->executeStatement("UPDATE user SET username = 'fu_o_z', email = 'e2@host.invalid' WHERE id = ?", [$x1]);
        $this->conn()->executeStatement("UPDATE user SET username = 'fu_o_b', email = 'e3@host.invalid' WHERE id = ?", [$x2]);
        $this->conn()->executeStatement("UPDATE user SET username = 'fu_o_c', email = 'e1@host.invalid' WHERE id = ?", [$x3]);
        $f = fn (...$extra) => array_keys(UserManager::getUsersFollowedByUser($me, null, false, false, false, ...$extra));

        $this->assertSame([$x3, $x2, $x1], $f(null, null, null, null, null, null, DRH), 'default (western name order): firstname, lastname');
        $this->assertSame([$x3, $x1, $x2], $f(null, null, 'lastname', 'asc', null, null, DRH));
        $this->assertSame([$x2, $x1, $x3], $f(null, null, 'lastname', 'desc', null, null, DRH));
        $this->assertSame([$x1, $x2, $x3], $f(null, null, 'firstname', 'desc', null, null, DRH));
        $this->assertSame([$x2, $x3, $x1], $f(null, null, 'username', 'asc', null, null, DRH));
        $this->assertSame([$x1, $x3, $x2], $f(null, null, 'username', 'desc', null, null, DRH));
        $this->assertSame([$x3, $x1, $x2], $f(null, null, 'email', 'asc', null, null, DRH));
        $this->assertSame([$x1, $x2, $x3], $f(null, null, 'user_id', 'asc', null, null, DRH));
        $this->assertSame([$x3, $x2, $x1], $f(null, null, 'user_id', 'desc', null, null, DRH));
        $this->assertSame([$x3, $x1, $x2], $f(null, null, 'u.lastname', 'ASC', null, null, DRH), 'the u. prefix is stripped, the direction is case-insensitive');
        $this->assertSame([$x3, $x1], $f(0, 2, 'lastname', 'asc', null, null, DRH));
        $this->assertSame([$x1], $f(1, 1, 'lastname', 'asc', null, null, DRH), 'offset 1, one row');
        $this->assertSame([$x2], $f(2, 5, 'lastname', 'asc', null, null, DRH));
        $this->assertSame([], $f(5, 5, 'lastname', 'asc', null, null, DRH));
        // A column the result does not have (a table position, or a crafted name) is ignored, never put in the SQL.
        $this->assertSame([$x3, $x2, $x1], $f(null, null, '1', 'asc', null, null, DRH));
        $this->assertSame([$x3, $x2, $x1], $f(null, null, 'id` DESC, (SELECT 1) -- ', 'asc', null, null, DRH));
        // A direction that is not asc/desc falls back to the default order.
        $this->assertSame([$x3, $x2, $x1], $f(null, null, 'lastname', 'sideways', null, null, DRH));

        $this->assertEquals(3, UserManager::getUsersFollowedByUser($me, null, false, false, true, null, null, null, null, null, null, DRH));
        $this->assertEquals(1, UserManager::getUsersFollowedByUser($me, null, false, false, true, null, null, null, null, null, null, DRH, 'Dora'));
        $this->assertEquals(0, UserManager::getUsersFollowedByUser($this->rawUser('opn'), null, false, false, true, null, null, null, null, null, null, DRH));
    }

    public function testPaginationIsStableWhenTheSortKeyTies(): void
    {
        $me = $this->rawUser('tb');
        $ids = [];
        foreach (range(1, 4) as $n) {
            $ids[] = $id = $this->rawUser('tb'.$n, 5, 'Same', 'Name');
            $this->link($id, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        }

        $this->assertSame([$ids[0], $ids[1]], array_keys(UserManager::getUsersFollowedByUser($me, null, false, false, false, 0, 2, 'lastname', 'asc', null, null, DRH)));
        $this->assertSame([$ids[2], $ids[3]], array_keys(UserManager::getUsersFollowedByUser($me, null, false, false, false, 2, 2, 'lastname', 'asc', null, null, DRH)));
    }

    public function testAccessUrlScope(): void
    {
        $me = $this->rawUser('au');
        $in = $this->rawUser('aui');
        $out = $this->rawUser('auo');
        $this->link($in, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->link($out, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->conn()->executeStatement(
            'INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES (?, 1, \'\', 1, 1, 2, 0)',
            ['http://fu-second-url.invalid/']
        );
        $second = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?', [$second, $out]);
        $this->fresh();

        $this->assertSame([$in], $this->ids(UserManager::getUsersFollowedByUser($me, null, false, false, false, null, null, null, null, null, null, DRH)));
        $this->assertEquals(1, UserManager::getUsersFollowedByUser($me, null, false, false, true, null, null, null, null, null, null, DRH));
    }

    // ------------------------------------------------------ teacher (COURSEMANAGER)

    public function testTeacherSeesRrhhUsersGeneralCoachSessionsCourseCoachSessionsAndOwnCourses(): void
    {
        $t = $this->rawUser('tc', COURSEMANAGER);
        $rrhh = $this->rawUser('tcr');
        $gcUser = $this->rawUser('tcg');
        $ccUser = $this->rawUser('tcc');
        $courseMate = $this->rawUser('tcm');
        $stranger = $this->rawUser('tcx');
        $otherSessionUser = $this->rawUser('tco');
        $noUrlUser = $this->rawUser('tcn');

        $this->link($rrhh, $t, UserRelUser::USER_RELATION_TYPE_RRHH);

        $gcSession = $this->rawSession('tcg');
        $this->sessionUser($gcSession, $t, SessionEntity::GENERAL_COACH);
        $this->sessionUser($gcSession, $gcUser, SessionEntity::STUDENT);

        $ccSession = $this->rawSession('tcc');
        $this->sessionCourseUser($ccSession, 1, $t, SessionEntity::COURSE_COACH);
        $this->sessionUser($ccSession, $ccUser, SessionEntity::STUDENT);

        $other = $this->rawSession('tco');
        $this->sessionUser($other, $otherSessionUser, SessionEntity::STUDENT);

        $noUrl = $this->rawSession('tcn', null, null, false);
        $this->sessionUser($noUrl, $t, SessionEntity::GENERAL_COACH);
        $this->sessionUser($noUrl, $noUrlUser, SessionEntity::STUDENT);

        $this->courseUser($t, 2, COURSEMANAGER);
        $this->courseUser($courseMate, 2, STUDENT);
        $this->courseUser($stranger, 1, STUDENT);

        $got = $this->ids(UserManager::getUsersFollowedByUser($t, null, false, false, false, null, null, null, null, null, null, COURSEMANAGER));
        foreach ([$rrhh, $gcUser, $ccUser, $courseMate] as $id) {
            $this->assertContains($id, $got);
        }
        foreach ([$stranger, $otherSessionUser, $noUrlUser] as $id) {
            $this->assertNotContains($id, $got);
        }
        // The teacher is a member of their own session/course rows: listed too.
        $this->assertContains($t, $got);

        $count = UserManager::getUsersFollowedByUser($t, null, false, false, true, null, null, null, null, null, null, COURSEMANAGER);
        $this->assertEquals(\count($got), $count, 'DISTINCT across the three branches');

        // User status and active filters apply to every branch.
        $students = $this->ids(UserManager::getUsersFollowedByUser($t, STUDENT, false, false, false, null, null, null, null, null, null, COURSEMANAGER));
        $this->assertSame($this->sorted([$rrhh, $gcUser, $ccUser, $courseMate]), $students);
        $this->conn()->executeStatement('UPDATE user SET active = 0 WHERE id IN (?, ?)', [$gcUser, $courseMate]);
        $act = $this->ids(UserManager::getUsersFollowedByUser($t, STUDENT, false, false, false, null, null, null, null, 1, null, COURSEMANAGER));
        $this->assertSame($this->sorted([$rrhh, $ccUser]), $act);
        $kw = $this->ids(UserManager::getUsersFollowedByUser($t, null, false, false, false, null, null, null, null, null, null, COURSEMANAGER, 'Lasttcc'));
        $this->assertSame([$ccUser], $kw);

        $paged = UserManager::getUsersFollowedByUser($t, STUDENT, false, false, false, 0, 2, 'user_id', 'asc', null, null, COURSEMANAGER);
        $this->assertCount(2, $paged);
    }

    public function testTeacherSessionVisibilityWindowOnlyAppliesToCourseCoachBranch(): void
    {
        $t = $this->rawUser('sv', COURSEMANAGER);
        $now = $this->rawUser('svn');
        $past = $this->rawUser('svp');
        $future = $this->rawUser('svf');
        $open = $this->rawUser('svo');
        $gcPast = $this->rawUser('svg');
        $startedNoEnd = $this->rawUser('svs');
        $notStartedNoEnd = $this->rawUser('svq');
        $noStartFutureEnd = $this->rawUser('svr');
        $noStartPastEnd = $this->rawUser('svt');

        $make = function (int $user, ?string $start, ?string $end, int $role = SessionEntity::COURSE_COACH) use ($t): void {
            $s = $this->rawSession('sv'.$user, $start, $end);
            if (SessionEntity::COURSE_COACH === $role) {
                $this->sessionCourseUser($s, 1, $t, SessionEntity::COURSE_COACH);
            } else {
                $this->sessionUser($s, $t, SessionEntity::GENERAL_COACH);
            }
            $this->sessionUser($s, $user, SessionEntity::STUDENT);
        };
        $make($now, '2000-01-01 00:00:00', '2099-01-01 00:00:00');
        $make($past, '2001-01-01 00:00:00', '2002-01-01 00:00:00');
        $make($future, '2090-01-01 00:00:00', '2091-01-01 00:00:00');
        $make($open, null, null);
        $make($gcPast, '2001-01-01 00:00:00', '2002-01-01 00:00:00', SessionEntity::GENERAL_COACH);
        $make($startedNoEnd, '2001-01-01 00:00:00', null);
        $make($notStartedNoEnd, '2090-01-01 00:00:00', null);
        $make($noStartFutureEnd, null, '2090-01-01 00:00:00');
        $make($noStartPastEnd, null, '2002-01-01 00:00:00');

        $all = $this->ids(UserManager::getUsersFollowedByUser($t, null, false, false, false, null, null, null, null, null, null, COURSEMANAGER, null, false));
        foreach ([$now, $past, $future, $open, $gcPast] as $id) {
            $this->assertContains($id, $all);
        }

        $visible = $this->ids(UserManager::getUsersFollowedByUser($t, null, false, false, false, null, null, null, null, null, null, COURSEMANAGER, null, true));
        $this->assertContains($now, $visible);
        $this->assertContains($open, $visible);
        $this->assertContains($gcPast, $visible, 'The general-coach branch ignores the date window.');
        $this->assertContains($startedNoEnd, $visible);
        $this->assertContains($noStartFutureEnd, $visible);
        $this->assertNotContains($notStartedNoEnd, $visible);
        $this->assertNotContains($noStartPastEnd, $visible);
        $this->assertNotContains($past, $visible);
        $this->assertNotContains($future, $visible);
    }

    public function testTeacherCourseCoachBranchRequiresCourseCoachStatus(): void
    {
        $t = $this->rawUser('cs', COURSEMANAGER);
        $u = $this->rawUser('csu');
        $s = $this->rawSession('cs');
        $this->sessionCourseUser($s, 1, $t, 0); // plain student status, not coach
        $this->sessionUser($s, $u, SessionEntity::STUDENT);

        $this->assertNotContains($u, $this->ids(UserManager::getUsersFollowedByUser($t, null, false, false, false, null, null, null, null, null, null, COURSEMANAGER)));
    }

    // ------------------------------------------------ DRH with access to all students

    public function testDrhWithAllStudentsWorkflowSeesEveryStudentOfTheUrlWithoutRelation(): void
    {
        $drh = $this->rawUser('da', DRH);
        $assigned = $this->rawUser('das', STUDENT);
        $unassigned = $this->rawUser('dau', STUDENT);
        $teacher = $this->rawUser('dat', COURSEMANAGER);
        $assignedTeacher = $this->rawUser('dax', COURSEMANAGER);
        $this->link($assigned, $drh, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->link($assignedTeacher, $drh, UserRelUser::USER_RELATION_TYPE_RRHH);

        $this->conn()->executeStatement(
            'INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES (?, 1, \'\', 1, 1, 2, 0)',
            ['http://fu-third-url.invalid/']
        );
        $thirdUrl = (int) $this->conn()->lastInsertId();
        $other = $this->rawUser('dao', STUDENT);
        $this->conn()->executeStatement('UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?', [$thirdUrl, $other]);

        $this->setWorkflow('true');
        $all = $this->ids(UserManager::get_users_followed_by_hrm($drh, 0, false, false, false, null, null, null, null, null, null, true));
        $this->assertContains($assigned, $all);
        $this->assertContains($unassigned, $all);
        $this->assertNotContains($teacher, $all, 'Students only by default.');
        $this->assertNotContains($other, $all, 'Still scoped to the current access URL.');

        $this->assertContains($unassigned, $this->ids(UserManager::get_users_followed_by_hrm($drh, STUDENT, false, false, false, null, null, null, null, null, null, true)));
        // Asking for another status keeps the assigned-users behaviour.
        $this->assertSame([$assignedTeacher], $this->ids(UserManager::get_users_followed_by_hrm($drh, COURSEMANAGER, false, false, false, null, null, null, null, null, null, true)));
        // Without the flag the setting is ignored.
        $this->assertSame([$assigned], $this->ids(UserManager::get_users_followed_by_hrm($drh, STUDENT, false, false, false, null, null, null, null, null, null, false)));

        $this->setWorkflow('false');
        $this->assertSame([$assigned], $this->ids(UserManager::get_users_followed_by_hrm($drh, STUDENT, false, false, false, null, null, null, null, null, null, true)));
    }

    private function setWorkflow(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.hrm_allow_access_to_all_students', $value);
        $this->fresh();
    }

    // ------------------------------------------------------------- $getSql mode

    public function testGetSqlModeReturnsTheMatchingUserIdsInsteadOfAnSqlString(): void
    {
        $me = $this->rawUser('gs');
        $s1 = $this->rawUser('gss1');
        $s2 = $this->rawUser('gss2');
        $this->link($s1, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->link($s2, $me, UserRelUser::USER_RELATION_TYPE_RRHH);
        $this->conn()->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$s2]);

        $ids = UserManager::getUsersFollowedByUser($me, null, true, true, false, null, null, null, null, null, null, DRH);
        $this->assertSame($this->sorted([$s1, $s2]), $ids);
        $this->assertSame([$s1], UserManager::getUsersFollowedByUser($me, null, true, true, false, null, null, null, null, 1, null, DRH), 'filters apply');

        // The list is meant to be bound into an IN() by the caller.
        $found = $this->conn()->fetchFirstColumn(
            'SELECT id FROM user WHERE id IN (?) ORDER BY id',
            [$ids],
            [ArrayParameterType::INTEGER]
        );
        $this->assertEquals($ids, $found);
    }

    // ------------------------------------------------ get_info_gradebook_certificate

    private function gradebookCategory(int $courseId, ?int $sessionId): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO gradebook_category (title, c_id, session_id, weight, visible, locked, certif_min_score, generate_certificates, is_requirement, depends, minimum_to_validate, gradebooks_to_validate_in_dependence, allow_skills_by_subcategory)
             VALUES (?, ?, ?, 100, 1, 0, 0, 0, 0, 0, 0, 0, 0)',
            ['fu_cat', $courseId, $sessionId]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function certificate(int $catId, int $userId, float $score): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO gradebook_certificate (cat_id, user_id, score_certificate, created_at, path_certificate) VALUES (?, ?, ?, NOW(), \'p\')',
            [$catId, $userId, $score]
        );
    }

    public function testGradebookCertificateIsFoundByCourseSessionAndUser(): void
    {
        $u = $this->rawUser('gc');
        $other = $this->rawUser('gco');
        $cat = $this->gradebookCategory(1, null);
        $this->certificate($cat, $u, 55);
        $this->fresh();

        $info = UserManager::get_info_gradebook_certificate(['real_id' => 1], 0, $u);
        $this->assertIsArray($info);
        $this->assertEquals($cat, $info['cat_id']);
        $this->assertEquals($u, $info['user_id']);
        $this->assertEquals(55, $info['score_certificate']);
        $this->assertArrayHasKey('grade', $info);

        $this->assertFalse(UserManager::get_info_gradebook_certificate(['real_id' => 1], 0, $other), 'other user');
        $this->assertFalse(UserManager::get_info_gradebook_certificate(['real_id' => 2], 0, $u), 'other course');
        $this->assertFalse(UserManager::get_info_gradebook_certificate(['real_id' => 1], 99999, $u), 'session without category');
    }

    public function testGradebookCertificateSessionCategoryIsDistinctFromBaseCourseOne(): void
    {
        $u = $this->rawUser('gs2');
        $s = $this->rawSession('gs2');
        $base = $this->gradebookCategory(1, null);
        $inSession = $this->gradebookCategory(1, $s);
        $this->certificate($inSession, $u, 70);
        $this->fresh();

        $this->assertFalse(UserManager::get_info_gradebook_certificate(['real_id' => 1], 0, $u), 'base category has no certificate');
        $info = UserManager::get_info_gradebook_certificate(['real_id' => 1], $s, $u);
        $this->assertEquals($inSession, $info['cat_id']);
        $this->assertNotEquals($base, $info['cat_id']);
    }

    public function testGradebookCertificateBaseCourseTreatsEmptyAndNullSessionAlike(): void
    {
        $u = $this->rawUser('gz');
        $cat = $this->gradebookCategory(2, null);
        $this->certificate($cat, $u, 40);
        $this->fresh();

        $info = UserManager::get_info_gradebook_certificate(['real_id' => 2], 0, $u);
        $this->assertEquals($cat, $info['cat_id']);
        $info = UserManager::get_info_gradebook_certificate(['real_id' => 2], null, $u);
        $this->assertEquals($cat, $info['cat_id']);
    }

    public function testGradebookCertificateLooksOnlyInTheFirstCategoryOfTheCourse(): void
    {
        $u = $this->rawUser('gf');
        $first = $this->gradebookCategory(2, null);
        $second = $this->gradebookCategory(2, null);
        $this->certificate($second, $u, 10);
        $this->fresh();

        $this->assertFalse(UserManager::get_info_gradebook_certificate(['real_id' => 2], 0, $u), 'only the lowest-id category is consulted');

        $this->certificate($first, $u, 20);
        $this->fresh();
        $this->assertEquals($first, UserManager::get_info_gradebook_certificate(['real_id' => 2], 0, $u)['cat_id']);
    }
}
