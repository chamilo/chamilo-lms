<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization tests (tier 3d) for SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus():
 * the users of the sessions, of the courses and of the followed-students list (three branches that overlap),
 * as an id list or as a count of distinct users. Fixtures are raw prepared inserts, tagged "sm3d_".
 */
final class SessionManagerTier3dCharacterizationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    /**
     * @var array<string, int>
     */
    private array $ids = [];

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
        $this->loginAs($this->getAdmin()->getId());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function loginAs(int $userId): void
    {
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        Container::getSession()->set('_user', ['id' => $userId]);
        $this->getEntityManager()->clear();
    }

    private function rawUser(string $suffix, array $extra = []): int
    {
        $name = 'sm3d_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code, last_login)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, ?, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\', ?)',
            [
                $name, $name, $name.'@example.com', $name.'@example.com', 'First'.$suffix, 'Last'.$suffix,
                json_encode(['ROLE_STUDENT']), $extra['status'] ?? 5, $extra['active'] ?? 1, $extra['last_login'] ?? null,
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);
        $this->ids[$suffix] = $id;

        return $id;
    }

    private function rawSession(string $title, bool $inUrl = true): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position, description)
             VALUES (?, 0, 0, 0, 1, 0, 0, \'\')',
            ['sm3d_'.$title]
        );
        $id = (int) $this->conn()->lastInsertId();
        if ($inUrl) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function rawCourse(string $title, bool $inUrl = true): int
    {
        $code = strtoupper('sm3d_'.$title.'_'.getmypid().'_'.(++$this->seq));
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['sm3d_'.$title, $code, $code, $code]
        );
        $id = (int) $this->conn()->lastInsertId();
        if ($inUrl) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function sessionUser(int $sessionId, int $courseId, int $userId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, 0, 1, 0, 0)',
            [$sessionId, $courseId, $userId]
        );
    }

    private function courseUser(int $courseId, int $userId, int $status = 5, int $relationType = 0): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (c_id, user_id, status, relation_type, user_course_cat, sort, legal_agreement, progress, is_tutor)
             VALUES (?, ?, ?, ?, 0, 0, 0, 0, 0)',
            [$courseId, $userId, $status, $relationType]
        );
    }

    private function sessionDrh(int $sessionId, int $userId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, 1, 0, NOW())',
            [$sessionId, $userId]
        );
    }

    private function follows(int $hrmId, int $userId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
            [$userId, $hrmId, UserRelUser::USER_RELATION_TYPE_RRHH]
        );
    }

    /**
     * @return array{hrm: int, c1: int}
     */
    private function world(bool $followStudents = true): array
    {
        $hrm = $this->rawUser('hrm', ['status' => DRH]);
        foreach (['u1', 'u2', 'u3', 'u4', 'u5', 'u6', 'u7'] as $n) {
            $this->rawUser($n);
        }
        $s1 = $this->rawSession('s1');
        $s2 = $this->rawSession('s2');
        $s3 = $this->rawSession('s3');
        $sOut = $this->rawSession('sout', false);
        $c1 = $this->rawCourse('c1');
        $c2 = $this->rawCourse('c2');
        $cOut = $this->rawCourse('cout', false);

        $this->sessionDrh($s1, $hrm);
        $this->sessionDrh($s2, $hrm);
        $this->sessionUser($s1, $c1, $this->ids['u1']);
        $this->sessionUser($s2, $c1, $this->ids['u2']);
        $this->sessionUser($s3, $c1, $this->ids['u3']);
        $this->sessionUser($sOut, $c1, $this->ids['u7']);
        $this->courseUser($c1, $this->ids['u4']);
        $this->courseUser($c2, $this->ids['u5']);
        $this->courseUser($cOut, $this->ids['u7']);
        // The manager follows the course c1 as a human resources manager.
        $this->courseUser($c1, $hrm, DRH, COURSE_RELATION_TYPE_RRHH);
        if ($followStudents) {
            $this->follows($hrm, $this->ids['u1']);
            $this->follows($hrm, $this->ids['u6']);
        }

        return ['hrm' => $hrm, 'c1' => $c1];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return int[] our users only, sorted
     */
    private function ours(array $rows): array
    {
        $mine = array_values($this->ids);
        $found = array_values(array_intersect(array_map(static fn ($r) => (int) $r['id'], $rows), $mine));
        sort($found);

        return $found;
    }

    private function expected(string ...$names): array
    {
        $ids = array_map(fn ($n) => $this->ids[$n], $names);
        sort($ids);

        return $ids;
    }

    public function testDrhAllWithTheFollowedStudents(): void
    {
        $w = $this->world();
        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm']);

        // Followed students u1 (also in the followed session s1) and u6 (in no session, no course): the third
        // branch brings every followed student of the url, the first two only those who are in a followed session
        // or course.
        $this->assertSame($this->expected('u1', 'u6'), $this->ours($rows));
        $this->assertArrayHasKey('user_id', $rows[0]);
        $this->assertSame((int) $rows[0]['id'], (int) $rows[0]['user_id']);
        $this->assertSame(
            2,
            (int) SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm'], true),
            'Count of distinct users: u1 is in two branches and counts once.'
        );
    }

    public function testDrhAllWithAnExplicitStudentListKeepsTheFollowedSessionsAndCoursesBranches(): void
    {
        $w = $this->world();
        $u = $this->ids;
        $students = [$u['u2'], $u['u3'], $u['u4'], $u['u5']];
        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
            'drh_all',
            $w['hrm'],
            false,
            null,
            null,
            '',
            'asc',
            null,
            null,
            null,
            [],
            $students
        );

        // The third branch (the users of the list inside the access url) brings all four; the overlap counts once.
        $this->assertSame($this->expected('u2', 'u3', 'u4', 'u5'), $this->ours($rows));
        $this->assertSame(4, (int) SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm'], true, null, null, '', 'asc', null, null, null, [], $students));
    }

    public function testDrhAllWithoutFollowedStudentsKeepsOnlyTheFollowedSessionsAndCourses(): void
    {
        $w = $this->world(false);
        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm']);

        // No student list: u1 (s1) and u2 (s2) through the followed sessions, u4 and the manager himself through
        // the followed course c1. u3 (session s3), u5 (course c2) and u7 (outside the url) are out.
        $this->assertSame($this->expected('u1', 'u2', 'u4', 'hrm'), $this->ours($rows));
        $this->assertSame(\count($rows), (int) SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm'], true));
    }

    public function testAdminHasNoSessionOrStudentRestriction(): void
    {
        $w = $this->world();
        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('admin', $this->getAdmin()->getId());

        // Every user of any session or course of the url, u7 only through a session/course outside the url, u6 in none.
        $this->assertSame($this->expected('u1', 'u2', 'u3', 'u4', 'u5', 'hrm'), $this->ours($rows));
        $count = (int) SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('admin', $this->getAdmin()->getId(), true);
        $this->assertSame(\count($rows), $count);
        $this->assertGreaterThanOrEqual(6, $count);
    }

    public function testDrhAllWithAnExplicitSessionListOnlyKeepsThoseSessions(): void
    {
        $w = $this->world();
        $u = $this->ids;
        $s3 = (int) $this->conn()->fetchOne("SELECT id FROM session WHERE title = 'sm3d_s3'");
        $students = [$u['u1'], $u['u2'], $u['u3']];
        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
            'drh_all',
            $w['hrm'],
            false,
            null,
            null,
            '',
            'asc',
            null,
            null,
            null,
            [$s3],
            $students
        );
        // All three come from the third branch anyway; the session list only narrows the first branch.
        $this->assertSame($this->expected('u1', 'u2', 'u3'), $this->ours($rows));
        $this->assertSame(3, (int) SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm'], true, null, null, '', 'asc', null, null, null, [$s3], $students));
    }

    public function testUserFiltersActiveKeywordLastConnectionStatusAndSoftDelete(): void
    {
        $w = $this->world();
        $u = $this->ids;
        $inactive = $this->rawUser('inactive', ['active' => 0]);
        $deleted = $this->rawUser('deleted', ['active' => -2]);
        $teacher = $this->rawUser('teacher', ['status' => 1]);
        $old = $this->rawUser('oldlogin', ['last_login' => '2001-01-01 00:00:00']);
        $recent = $this->rawUser('recentlogin', ['last_login' => '2030-01-01 00:00:00']);
        $c2 = (int) $this->conn()->fetchOne("SELECT id FROM course WHERE title = 'sm3d_c2'");
        foreach ([$inactive, $deleted, $teacher, $old, $recent, $u['u5']] as $uid) {
            if ($uid !== $u['u5']) {
                $this->courseUser($c2, $uid);
            }
        }
        $call = fn (array $args) => SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
            'drh_all',
            $w['hrm'],
            $args['count'] ?? false,
            null,
            null,
            '',
            'asc',
            $args['keyword'] ?? null,
            $args['active'] ?? null,
            $args['last'] ?? null,
            [],
            [$u['u5'], $inactive, $deleted, $teacher, $old, $recent],
            $args['status'] ?? null
        );

        $all = $call([]);
        $this->assertSame($this->expected('u5', 'inactive', 'teacher', 'oldlogin', 'recentlogin'), $this->ours($all), 'Soft-deleted users are never returned.');
        $this->assertSame($this->expected('u5', 'teacher', 'oldlogin', 'recentlogin'), $this->ours($call(['active' => 1])));
        $this->assertSame($this->expected('inactive'), $this->ours($call(['active' => 0])));
        $this->assertSame($this->expected('teacher'), $this->ours($call(['status' => 1])));
        $this->assertSame($this->expected('oldlogin'), $this->ours($call(['keyword' => 'Lastoldlogin'])));
        $this->assertSame($this->expected('oldlogin'), $this->ours($call(['keyword' => 'sm3d_oldlogin_'.getmypid()])));
        // Users that never logged in, or logged in before the date.
        $this->assertSame($this->expected('u5', 'inactive', 'teacher', 'oldlogin'), $this->ours($call(['last' => '2020-01-01 00:00:00'])));
        $this->assertSame(4, (int) $call(['last' => '2020-01-01 00:00:00', 'count' => true]));
        $this->assertSame(1, (int) $call(['keyword' => 'Lastrecentlogin', 'count' => true]));
    }

    public function testOrderAndLimit(): void
    {
        $w = $this->world();
        $u = $this->ids;
        $students = [$u['u2'], $u['u3'], $u['u4']];
        $get = fn (string $column, string $dir, $from = null, $n = null) => array_map(
            static fn ($r) => (int) $r['id'],
            SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $w['hrm'], false, $from, $n, $column, $dir, null, null, null, [], $students)
        );

        $this->assertSame([$u['u4'], $u['u3'], $u['u2']], $get('u.id', 'desc'));
        $this->assertSame([$u['u2'], $u['u3'], $u['u4']], $get('u.id', 'asc'));
        $this->assertSame([$u['u3']], $get('u.id', 'asc', 1, 1));
        // Default column: the last name (or the first name with the western name order), here u2 < u3 < u4.
        $this->assertSame([$u['u2'], $u['u3'], $u['u4']], $get('', 'asc'));
        $this->assertSame([$u['u4'], $u['u3'], $u['u2']], $get('', 'desc'));
        // An invalid direction falls back to ascending.
        $this->assertSame([$u['u2'], $u['u3'], $u['u4']], $get('u.id', 'sideways'));
    }

    public function testDrhAllWithoutFollowedSessionsOrCoursesSeesNobody(): void
    {
        // A manager who follows nothing (and no student) must not get the users of every session and course.
        $hrm = $this->rawUser('hrm', ['status' => DRH]);
        $this->rawUser('u2');
        $s = $this->rawSession('s1');
        $c = $this->rawCourse('c1');
        $this->sessionUser($s, $c, $this->ids['u2']);
        $this->courseUser($c, $this->ids['u2']);

        $this->assertSame([], SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $hrm));
        $this->assertSame(0, (int) SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $hrm, true));

        // He follows the session but no course: only the session branch brings users.
        $this->sessionDrh($s, $hrm);
        $this->getEntityManager()->clear();
        $u3 = $this->rawUser('u3');
        $c2 = $this->rawCourse('c2');
        $this->courseUser($c2, $u3);
        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', $hrm);
        $this->assertSame($this->expected('u2'), $this->ours($rows), 'u3 is in a course the manager does not follow.');
    }

    public function testStatusesWithoutRestrictionStillSeeEveryCourseAndSession(): void
    {
        // The admin and drh statuses never restrict by followed sessions or courses.
        $hrm = $this->rawUser('hrm', ['status' => DRH]);
        $this->rawUser('u2');
        $c = $this->rawCourse('c1');
        $this->courseUser($c, $this->ids['u2']);

        $rows = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh', $hrm);
        $this->assertContains($this->ids['u2'], $this->ours($rows));
        $this->assertNotContains($this->ids['hrm'], $this->ours($rows));
    }

    public function testListsLargerThanTheInListLimitGiveTheSameAnswer(): void
    {
        $w = $this->world();
        $u = $this->ids;
        $students = [$u['u1'], $u['u2'], $u['u3'], $u['u4'], $u['u5'], $u['u6']];
        $call = fn (bool $count, $from = null, $n = null, string $dir = 'asc') => SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
            'drh_all',
            $w['hrm'],
            $count,
            $from,
            $n,
            'u.id',
            $dir,
            null,
            null,
            null,
            [],
            $students
        );
        $ids = static fn (array $rows): array => array_map(static fn ($r) => (int) $r['id'], $rows);

        $normal = [$ids($call(false)), $ids($call(false, 1, 2, 'desc')), (int) $call(true)];
        $keep = SessionManager::$inListChunkSize;
        SessionManager::$inListChunkSize = 2;

        try {
            $chunked = [$ids($call(false)), $ids($call(false, 1, 2, 'desc')), (int) $call(true)];
            $rowShape = $call(false)[0];
        } finally {
            SessionManager::$inListChunkSize = $keep;
        }

        $this->assertSame($normal, $chunked);
        $this->assertSame(6, $normal[2]);
        $this->assertSame([$u['u1'], $u['u2'], $u['u3'], $u['u4'], $u['u5'], $u['u6']], $normal[0]);
        $this->assertSame(['id', 'user_id'], array_keys($rowShape));
    }
}
