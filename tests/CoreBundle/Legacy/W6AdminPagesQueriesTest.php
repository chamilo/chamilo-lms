<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AdminPageQueryHelper;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use ZombieManager;

/**
 * The reads of the legacy admin pages moved to AdminPageQueryHelper (course edit teachers, import by e-mail, users
 * export, data privacy list, session overview) and the zombie users report. Fixtures start with "w6_".
 */
final class W6AdminPagesQueriesTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    private function conn(): Connection
    {
        return $this->em()->getConnection();
    }

    private function person(string $username, string $first, string $last, int $status = 1): User
    {
        $user = $this->createUser($username);
        $this->conn()->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ?, status = ? WHERE id = ?',
            [$first, $last, $status, $user->getId()]
        );

        return $user;
    }

    private function subscribe(Course $course, User $user, int $status, int $relationType = 0): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (c_id, user_id, status, relation_type, visibility, sort, user_course_cat, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0, 0)',
            [$course->getId(), $user->getId(), $status, $relationType]
        );
    }

    private function urlId(): int
    {
        return (int) $this->getAccessUrl()->getId();
    }

    public function testCourseTeachersAreOrderedByTheNameOrderOfThePlatform(): void
    {
        $course = $this->createCourse('w6_teachers');
        $zed = $this->person('w6_t_zed', 'Ann', 'Zed');
        $amy = $this->person('w6_t_amy', 'Zoe', 'Amy');
        $student = $this->person('w6_t_stu', 'Stu', 'Dent');
        $this->subscribe($course, $zed, 1);
        $this->subscribe($course, $amy, 1);
        $this->subscribe($course, $student, 5);

        $this->assertSame([(int) $amy->getId(), (int) $zed->getId()], AdminPageQueryHelper::getCourseTeacherIds($this->em(), (int) $course->getId(), false));
        $this->assertSame([(int) $zed->getId(), (int) $amy->getId()], AdminPageQueryHelper::getCourseTeacherIds($this->em(), (int) $course->getId(), true));
    }

    public function testPlatformTeachersAreOnlyTeachersAndCanBeScopedToTheUrl(): void
    {
        $inUrl = $this->person('w6_p_in', 'Ina', 'Aaa');
        $outUrl = $this->person('w6_p_out', 'Out', 'Aab');
        $learner = $this->person('w6_p_learner', 'Lea', 'Aac', 5);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$outUrl->getId()]);

        $all = array_column(AdminPageQueryHelper::getPlatformTeachers($this->em(), null, false), 'user_id');
        $this->assertContains((int) $inUrl->getId(), $all);
        $this->assertContains((int) $outUrl->getId(), $all);
        $this->assertNotContains((int) $learner->getId(), $all);

        $scoped = AdminPageQueryHelper::getPlatformTeachers($this->em(), $this->urlId(), false);
        $ids = array_column($scoped, 'user_id');
        $this->assertContains((int) $inUrl->getId(), $ids);
        $this->assertNotContains((int) $outUrl->getId(), $ids);
        $this->assertSame(['user_id', 'lastname', 'firstname'], array_keys($scoped[0]));
    }

    public function testCourseTutorNameAndAddTeachersFlag(): void
    {
        $course = $this->createCourse('w6_tutor');
        $this->conn()->executeStatement('UPDATE course SET tutor_name = ? WHERE id = ?', ['Prof X', $course->getId()]);

        $this->assertSame('Prof X', AdminPageQueryHelper::getCourseTutorName($this->em(), (string) $course->getCode()));
        $this->assertNull(AdminPageQueryHelper::getCourseTutorName($this->em(), 'W6-NO-SUCH-COURSE'));

        AdminPageQueryHelper::setAddTeachersToSessionsCourses($this->em(), (int) $course->getId(), true);
        $this->assertSame('1', (string) $this->conn()->fetchOne('SELECT add_teachers_to_sessions_courses FROM course WHERE id = ?', [$course->getId()]));
        AdminPageQueryHelper::setAddTeachersToSessionsCourses($this->em(), (int) $course->getId(), false);
        $this->assertSame('0', (string) $this->conn()->fetchOne('SELECT add_teachers_to_sessions_courses FROM course WHERE id = ?', [$course->getId()]));
    }

    public function testLiveCourseCodeIgnoresDeletedCourses(): void
    {
        $course = $this->createCourse('w6_live');
        $code = (string) $course->getCode();
        $this->assertTrue(AdminPageQueryHelper::liveCourseCodeExists($this->em(), $code));
        $this->assertFalse(AdminPageQueryHelper::liveCourseCodeExists($this->em(), 'W6-NO-SUCH-COURSE'));

        // The deleted_course filter would hide the row anyway: the condition must hold without it.
        $this->em()->getFilters()->disable('deleted_course');
        $this->conn()->executeStatement('UPDATE course SET deleted_at = NOW() WHERE id = ?', [$course->getId()]);
        $this->assertFalse(AdminPageQueryHelper::liveCourseCodeExists($this->em(), $code));
    }

    public function testUserLookupByEmailAndSubscriptionsLeaveHumanResourcesOut(): void
    {
        $user = $this->createUser('w6_mail', '', 'w6_mail_user@example.com');
        $this->assertSame((int) $user->getId(), AdminPageQueryHelper::getUserIdByEmail($this->em(), 'w6_mail_user@example.com'));
        $this->assertNull(AdminPageQueryHelper::getUserIdByEmail($this->em(), 'w6_nobody@example.com'));
        // The injection attempt is a plain value, not SQL.
        $this->assertNull(AdminPageQueryHelper::getUserIdByEmail($this->em(), "x' OR '1'='1"));

        $one = $this->createCourse('w6_sub_one');
        $two = $this->createCourse('w6_sub_two');
        $hr = $this->createCourse('w6_sub_hr');
        $this->subscribe($one, $user, 5);
        $this->subscribe($two, $user, 1);
        $this->subscribe($hr, $user, 1, 1);

        $this->assertSame(
            [(int) $one->getId() => 5, (int) $two->getId() => 1],
            AdminPageQueryHelper::getUserCourseStatuses($this->em(), (int) $user->getId())
        );
    }

    public function testCoursePickerListsLiveCoursesOrderedByVisualCode(): void
    {
        $b = $this->createCourse('w6_pick_b');
        $a = $this->createCourse('w6_pick_a');
        $gone = $this->createCourse('w6_pick_gone');
        // The visual code order is the reverse of the title order.
        $this->conn()->executeStatement('UPDATE course SET visual_code = ? WHERE id = ?', ['W6A', $b->getId()]);
        $this->conn()->executeStatement('UPDATE course SET visual_code = ? WHERE id = ?', ['W6B', $a->getId()]);
        $this->em()->getFilters()->disable('deleted_course');
        $this->conn()->executeStatement('UPDATE course SET deleted_at = NOW() WHERE id = ?', [$gone->getId()]);

        $codes = array_column(AdminPageQueryHelper::getCoursePickerList($this->em(), null), 'visual_code');
        $this->assertContains('W6A', $codes);
        $this->assertNotContains((string) $gone->getCode(), array_column(AdminPageQueryHelper::getCoursePickerList($this->em(), null), 'code'));
        $this->assertLessThan(array_search('W6B', $codes, true), array_search('W6A', $codes, true));

        $this->conn()->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$b->getId()]);
        $scoped = array_column(AdminPageQueryHelper::getCoursePickerList($this->em(), $this->urlId()), 'code');
        $this->assertContains((string) $a->getCode(), $scoped);
        $this->assertNotContains((string) $b->getCode(), $scoped);
    }

    public function testUserCountCountsEveryUser(): void
    {
        $before = AdminPageQueryHelper::countUsers($this->em());
        $this->createUser('w6_count');
        $this->assertSame($before + 1, AdminPageQueryHelper::countUsers($this->em()));
        $this->assertSame((int) $this->conn()->fetchOne('SELECT COUNT(*) FROM user'), AdminPageQueryHelper::countUsers($this->em()));
    }

    private function sessionWith(string $tag): SessionEntity
    {
        return $this->createSession($tag);
    }

    public function testSessionOverviewShowsUsersWithTheirUrlAndHidesManagersAndDeleted(): void
    {
        $session = $this->sessionWith('w6_overview');
        $sid = (int) $session->getId();
        $ok = $this->person('w6_o_ok', 'Ok', 'Bbb');
        $noUrl = $this->person('w6_o_nourl', 'No', 'Aaa');
        $other = $this->person('w6_o_other', 'Ot', 'Ccc');
        $drh = $this->person('w6_o_drh', 'Dr', 'Ddd');
        $deleted = $this->person('w6_o_del', 'De', 'Eee');
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id IN (?, ?)', [$noUrl->getId(), $other->getId()]);
        $this->conn()->executeStatement(
            "INSERT INTO access_url (lft, lvl, rgt, url, description, active, created_by) VALUES (1, 0, 2, 'http://w6-other/', '', 1, ?)",
            [$this->getAdmin()->getId()]
        );
        $this->conn()->executeStatement(
            'INSERT INTO access_url_rel_user (user_id, access_url_id) VALUES (?, ?)',
            [$other->getId(), $this->conn()->lastInsertId()]
        );
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$deleted->getId()]);
        foreach ([[$ok, 0], [$noUrl, 0], [$other, 0], [$drh, 1], [$deleted, 0]] as [$u, $rel]) {
            $this->conn()->executeStatement(
                'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, ?, 0, NOW())',
                [$sid, $u->getId(), $rel]
            );
        }
        $this->assertSame(1, Session::DRH);

        // The general coach of the fixture session is listed too: keep the fixtures.
        $mine = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $r): bool => str_starts_with($r['username'], 'w6_o_')));
        $all = $mine(AdminPageQueryHelper::getSessionUsersWithAccessUrl($this->em(), $sid, $this->urlId(), false, false));
        $byUser = array_column($all, 'access_url_id', 'user_id');
        $this->assertSame([(int) $noUrl->getId(), (int) $ok->getId()], array_column($all, 'user_id'), 'ordered by last name; managers, deleted and other-URL users absent');
        $this->assertNull($byUser[(int) $noUrl->getId()]);
        $this->assertSame($this->urlId(), $byUser[(int) $ok->getId()]);

        $problems = $mine(AdminPageQueryHelper::getSessionUsersWithAccessUrl($this->em(), $sid, $this->urlId(), true, false));
        $this->assertSame([(int) $noUrl->getId()], array_column($problems, 'user_id'));
        $this->assertSame(['user_id', 'lastname', 'firstname', 'username', 'access_url_id'], array_keys($problems[0]));
    }

    /**
     * legacy-admin-07: add_user_to_url must only accept a user who actually belongs to a session of the
     * current access URL -- not an arbitrary account pulled in from another tenant's URL.
     */
    public function testUserHasSessionInAccessUrlIsScopedToSessionsOfThatUrl(): void
    {
        $session = $this->sessionWith('w6_hasurl');
        $sid = (int) $session->getId();
        $inSession = $this->person('w6_hu_in', 'In', 'Aaa');
        $outsider = $this->person('w6_hu_out', 'Out', 'Bbb');
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, 0, 0, NOW())',
            [$sid, $inSession->getId()]
        );

        $this->assertTrue(AdminPageQueryHelper::userHasSessionInAccessUrl($this->em(), (int) $inSession->getId(), $this->urlId()));
        $this->assertFalse(AdminPageQueryHelper::userHasSessionInAccessUrl($this->em(), (int) $outsider->getId(), $this->urlId()));
        $this->assertFalse(AdminPageQueryHelper::userHasSessionInAccessUrl($this->em(), (int) $inSession->getId(), $this->urlId() + 99999));
    }

    public function testExportScopesAndColumns(): void
    {
        $course = $this->createCourse('w6_export');
        $session = $this->sessionWith('w6_export_session');
        $sid = (int) $session->getId();
        $b = $this->person('w6_e_b', 'Abe', 'Bbb');
        $a = $this->person('w6_e_a', 'Zed', 'Aaa');
        $hr = $this->person('w6_e_hr', 'Hr', 'Hhh');
        $gone = $this->person('w6_e_gone', 'Go', 'Ggg');
        $this->subscribe($course, $b, 5);
        $this->subscribe($course, $a, 1);
        $this->subscribe($course, $hr, 1, 1);
        $this->subscribe($course, $gone, 5);
        $this->conn()->executeStatement('UPDATE user SET active = -2, official_code = ? WHERE id = ?', ['W6G', $gone->getId()]);
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress) VALUES (?, ?, ?, 0, 1, 0, 0)',
            [$sid, $course->getId(), $b->getId()]
        );
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, 0, 0, NOW())',
            [$sid, $a->getId()]
        );

        // The session of the fixture also lists its general coach: look at the fixtures only.
        $ids = static fn (array $rows): array => array_column(
            array_filter($rows, static fn (array $r): bool => str_starts_with((string) $r['UserName'], 'w6_e_')),
            'UserId'
        );
        $inCourse = AdminPageQueryHelper::getUsersForExport($this->em(), ['course' => (int) $course->getId()], false, false, null);
        $this->assertSame([(int) $a->getId(), (int) $b->getId(), (int) $gone->getId()], $ids($inCourse), 'by last name, HR manager left out, deleted kept when asked');
        $this->assertSame(
            ['UserId', 'LastName', 'FirstName', 'Email', 'UserName', 'Status', 'OfficialCode', 'RegistrationDate'],
            array_keys($inCourse[0])
        );
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $inCourse[0]['RegistrationDate']);

        $live = AdminPageQueryHelper::getUsersForExport($this->em(), ['course' => (int) $course->getId()], true, true, null);
        $this->assertSame([(int) $a->getId(), (int) $b->getId()], $ids($live));
        $this->assertArrayHasKey('Password', $live[0]);
        $this->assertSame(
            ['UserId', 'LastName', 'FirstName', 'Email', 'UserName', 'Password', 'Status', 'OfficialCode', 'RegistrationDate'],
            array_keys($live[0])
        );

        $inSessionCourse = AdminPageQueryHelper::getUsersForExport($this->em(), ['session' => $sid, 'course' => (int) $course->getId()], false, true, null);
        $this->assertSame([(int) $b->getId()], $ids($inSessionCourse));

        $inSession = AdminPageQueryHelper::getUsersForExport($this->em(), ['session' => $sid], false, true, null);
        $this->assertSame([(int) $a->getId()], array_values($ids($inSession)));

        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$a->getId()]);
        $scoped = AdminPageQueryHelper::getUsersForExport($this->em(), ['course' => (int) $course->getId()], false, true, $this->urlId());
        $this->assertSame([(int) $b->getId()], $ids($scoped));

        $everyone = $ids(AdminPageQueryHelper::getUsersForExport($this->em(), [], false, false, null));
        $this->assertContains((int) $gone->getId(), $everyone);
        $this->assertNotContains((int) $gone->getId(), $ids(AdminPageQueryHelper::getUsersForExport($this->em(), [], false, true, null)));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function privacyFields(): array
    {
        $ids = [];
        foreach (['w6_delete_legal', 'w6_delete_account'] as $variable) {
            $this->conn()->executeStatement(
                'INSERT INTO extra_field (item_type, value_type, variable, display_text, visible_to_self, visible_to_others, changeable, filter, created_at, auto_remove)
                 VALUES (1, 13, ?, ?, 0, 0, 0, 0, NOW(), 0)',
                [$variable, $variable]
            );
            $ids[] = (int) $this->conn()->lastInsertId();
        }

        return [$ids[0], $ids[1]];
    }

    private function request(int $fieldId, User $user, string $value = '1'): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_values (field_id, field_value, item_id, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
            [$fieldId, $value, $user->getId()]
        );
    }

    public function testDataPrivacyRequestsKeepRequestsOnlyAndApplyTheFilters(): void
    {
        $fields = $this->privacyFields();
        $alice = $this->person('w6_d_alice', 'Alice', 'Wonder');
        $bob = $this->person('w6_d_bob', 'Bob', 'Builder');
        $carol = $this->person('w6_d_carol', 'Carol', 'Singer');
        $none = $this->person('w6_d_none', 'Nora', 'Request');
        $del = $this->person('w6_d_del', 'Dee', 'Leted');
        $this->request($fields[0], $alice);
        $this->request($fields[1], $bob);
        $this->request($fields[0], $carol, '0');
        $this->request($fields[1], $del);
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$del->getId()]);
        $this->conn()->executeStatement('UPDATE user SET active = 0, creator_id = 987654 WHERE id = ?', [$bob->getId()]);

        $em = $this->em();
        $count = static fn (array $criteria): int => AdminPageQueryHelper::countDataPrivacyRequests($em, $criteria, [$fields[0], $fields[1]]);
        $rows = static fn (array $criteria, int $col = 3, string $dir = 'ASC'): array => AdminPageQueryHelper::getDataPrivacyRequests(
            $em,
            $criteria,
            [$fields[0], $fields[1]],
            true,
            $col,
            $dir,
            0,
            50
        );

        $this->assertSame(2, $count([]), 'value 1 only, deleted user out');
        $all = $rows([]);
        $this->assertSame([(int) $alice->getId(), (int) $bob->getId()], array_column($all, 0));
        $this->assertCount(14, $all[0]);
        $this->assertGreaterThan(0, (int) $all[0][11], 'The old password slot now contains the request record ID');
        $this->assertSame(1, $count(['request_field_id' => $fields[0]]));
        $this->assertSame($fields[0], (int) $all[0][12]);
        $this->assertSame($fields[1], (int) $all[1][12]);

        $this->assertSame([(int) $bob->getId(), (int) $alice->getId()], array_column($rows([], 3, 'DESC'), 0));
        $this->assertSame([(int) $alice->getId()], array_column($rows(['keyword' => 'Wonder']), 0));
        $this->assertSame([(int) $alice->getId()], array_column($rows(['keyword' => 'Alice Wonder']), 0), 'full name in either order');
        $this->assertSame([(int) $alice->getId()], array_column($rows(['keyword' => 'Wonder Alice']), 0));
        $this->assertSame(1, $count(['creator_id' => 987654]));

        $adv = ['advanced' => true, 'status' => '%', 'firstname' => 'Bo'];
        $this->assertSame([(int) $bob->getId()], array_column($rows($adv), 0));
        $this->assertSame(1, $count(['advanced' => true, 'status' => '', 'firstname' => 'Bo']), 'an empty status means any status');
        $this->assertSame(1, $count(['advanced' => true, 'firstname' => 'Bo']), 'no status given means any status');
        $this->assertSame(0, $count(['advanced' => true, 'status' => '5', 'firstname' => 'Bo']), 'a given status still filters');
        $this->assertSame([(int) $alice->getId()], array_column($rows(['advanced' => true, 'status' => '%', 'active' => true]), 0));
        $this->assertSame([(int) $bob->getId()], array_column($rows(['advanced' => true, 'status' => '%', 'inactive' => true]), 0));
        $this->assertSame(2, $count(['advanced' => true, 'status' => '%', 'active' => true, 'inactive' => true]));

        $this->conn()->executeStatement('UPDATE user SET roles = ? WHERE id = ?', [json_encode(['ROLE_ADMIN']), $alice->getId()]);
        $this->assertSame([(int) $alice->getId()], array_column($rows(['advanced' => true, 'status' => '%', 'admin' => true]), 0));

        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$bob->getId()]);
        $this->assertSame(1, $count(['access_url_id' => $this->urlId(), 'keyword' => 'w6_d_']));
        $this->assertSame(2, $count(['keyword' => 'w6_d_']));

        $this->assertCount(1, AdminPageQueryHelper::getDataPrivacyRequests($em, [], [$fields[0], $fields[1]], true, 0, 'ASC', 1, 1));
        $this->assertSame([], AdminPageQueryHelper::getDataPrivacyRequests($em, ['keyword' => "'; DROP TABLE user; --"], [$fields[0], $fields[1]], true, 0, 'ASC', 0, 5));
        $this->assertNotNull($none);
    }

    public function testZombiesAreUsersWhoseLatestLoginIsOldEnough(): void
    {
        $old = $this->person('w6_z_old', 'Olga', 'Zold');
        $recent = $this->person('w6_z_recent', 'Rex', 'Zrecent');
        $both = $this->person('w6_z_both', 'Bo', 'Zboth');
        $inactive = $this->person('w6_z_inactive', 'Ina', 'Zinactive');
        $deleted = $this->person('w6_z_deleted', 'Del', 'Zdeleted');
        $this->conn()->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$inactive->getId()]);
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$deleted->getId()]);
        foreach ([[$old, '2001-05-01 10:00:00'], [$recent, '2999-01-01 10:00:00'], [$both, '2001-02-01 10:00:00'], [$both, '2999-02-01 10:00:00'], [$inactive, '2001-03-01 10:00:00'], [$deleted, '2001-04-01 10:00:00']] as [$u, $date]) {
            $this->conn()->executeStatement('INSERT INTO track_e_login (login_user_id, login_date, user_ip) VALUES (?, ?, ?)', [$u->getId(), $date, '127.0.0.1']);
        }

        $ceiling = (string) strtotime('2010-01-01 00:00:00');
        $ids = static fn (array $rows): array => array_column($rows, 'id');

        $active = ZombieManager::listZombies($ceiling, true, 0, 100000, 'user.id', 'asc');
        $mine = array_values(array_filter($active, static fn (array $r): bool => str_starts_with((string) $r['username'], 'w6_z_')));
        $this->assertSame([(int) $old->getId()], array_map('intval', $ids($mine)), 'latest login decides, inactive and deleted out');

        $everyone = ZombieManager::listZombies($ceiling, false, 0, 100000, 'user.id', 'asc');
        $mineAll = array_values(array_filter($everyone, static fn (array $r): bool => str_starts_with((string) $r['username'], 'w6_z_')));
        $this->assertSame([(int) $old->getId(), (int) $inactive->getId()], array_map('intval', $ids($mineAll)));
        $this->assertSame(['id', 'official_code', 'firstname', 'lastname', 'username', 'email', 'status', 'created_at', 'active', 'login_date', 'auth_sources'], array_keys($mineAll[0]));
        $this->assertSame('2001-05-01 10:00:00', $mineAll[0]['login_date']);

        // Without paging (the count of the report) there is no auth_sources column and every row comes back.
        $counted = ZombieManager::listZombies($ceiling, false, null, null);
        $this->assertArrayNotHasKey('auth_sources', $counted[0]);
        $this->assertGreaterThanOrEqual(2, \count($counted));

        $byLoginDesc = ZombieManager::listZombies($ceiling, false, 0, 100000, 'user.login_date', 'desc');
        $loginOrder = array_values(array_filter(array_column($byLoginDesc, 'username'), static fn (string $n): bool => str_starts_with($n, 'w6_z_')));
        $this->assertSame(['w6_z_old', 'w6_z_inactive'], $loginOrder, 'latest login first; the older user has the smaller id');

        // An unknown sort column or direction falls back to the safe default instead of reaching the query.
        $fallback = ZombieManager::listZombies($ceiling, false, 0, 5, 'id; DROP TABLE user', 'sideways');
        $this->assertNotEmpty($fallback);

        $page = ZombieManager::listZombies($ceiling, false, 0, 1, 'user.id', 'asc');
        $this->assertCount(1, $page);
        $this->assertNotNull(new DateTime());
    }

    public function testConvertedPagesHaveNoRawQueryAndTheUrlFixLinkCarriesAToken(): void
    {
        $root = \dirname(__DIR__, 3).'/public/main/';
        foreach (['admin/course_edit.php', 'admin/user_export.php', 'user/user_export.php', 'admin/user_list_consent.php', 'admin/subscribe_user2course.php', 'admin/access_url_check_user_session.php', 'inc/lib/zombie/zombie_manager.class.php'] as $file) {
            $this->assertStringNotContainsString('Database::query(', (string) file_get_contents($root.$file), $file);
        }
        // The "add this user to the URL" link changes data: it needs the session token, like the consent list links.
        $page = (string) file_get_contents($root.'admin/access_url_check_user_session.php');
        $this->assertStringContainsString("Security::check_token('get')", $page);
        $this->assertStringContainsString('&sec_token=', $page);
    }

    /**
     * legacy-admin-06/07: api_protect_admin_script(true) also admits SESSION admins. update_schema.php lets a
     * platform-wide-destructive DDL run (including DROP COLUMN on any table), and access_url_check_user_session.php
     * lets a session admin attach any user of any other URL to their own URL. Both must require a global admin.
     */
    public function testSchemaUpdateAndUrlUserAssignmentRequireAGlobalAdmin(): void
    {
        $root = \dirname(__DIR__, 3).'/public/main/';
        foreach (['admin/update_schema.php', 'admin/access_url_check_user_session.php'] as $file) {
            $source = (string) file_get_contents($root.$file);
            $this->assertStringContainsString('api_protect_global_admin_script();', $source, $file);
            $this->assertStringNotContainsString('api_protect_admin_script(true)', $source, $file);
        }
    }

    /**
     * legacy-admin-06/07 follow-up: a ROLE_GLOBAL_ADMIN can still be scoped to a URL subtree (not truly
     * unrestricted, see AccessUrlScopeHelper), so the global-admin gate alone is not enough for a platform-wide
     * DDL script or a cross-URL user assignment. Both pages must also check the actor's URL scope, and
     * access_url_check_user_session.php must confirm the target user actually belongs to a session of this URL.
     */
    public function testSchemaUpdateAndUrlUserAssignmentAlsoCheckTheActorsUrlScope(): void
    {
        $root = \dirname(__DIR__, 3).'/public/main/';

        $schemaUpdate = (string) file_get_contents($root.'admin/update_schema.php');
        $this->assertStringContainsString('getAccessUrlScopeHelper()->isUnrestricted($currentUser)', $schemaUpdate);

        $urlSession = (string) file_get_contents($root.'admin/access_url_check_user_session.php');
        $this->assertStringContainsString('isUserManaged($currentUser, $user_id)', $urlSession);
        $this->assertStringContainsString('isUrlManaged($currentUser, $url_id)', $urlSession);
        $this->assertStringContainsString('AdminPageQueryHelper::userHasSessionInAccessUrl(', $urlSession);
    }
}
