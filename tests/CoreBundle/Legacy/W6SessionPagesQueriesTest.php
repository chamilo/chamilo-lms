<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The queries behind session/add_users_to_session_course.php (user pickers of the course registration of a session)
 * and session/session_export.php (export of sessions). Fixtures start with "w6s_".
 */
final class W6SessionPagesQueriesTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const NO_URL = -1;
    private const OTHER_URL = 987654;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/session/add_users_to_session_course.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function person(string $username, string $first, string $last, ?string $officialCode = null, int $status = 1): User
    {
        $user = $this->createUser($username);
        $this->conn()->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ?, official_code = ?, status = ? WHERE id = ?',
            [$first, $last, $officialCode, $status, $user->getId()]
        );

        return $user;
    }

    private function subscribe(SessionEntity $session, User $user, int $relationType): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, ?, 0, NOW())',
            [$session->getId(), $user->getId(), $relationType]
        );
    }

    private function register(SessionEntity $session, Course $course, User $user, int $status = 0): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$session->getId(), $course->getId(), $user->getId(), $status]
        );
    }

    private function urlId(): int
    {
        return (int) $this->conn()->fetchOne('SELECT access_url_id FROM access_url_rel_user WHERE user_id = ? LIMIT 1', [$this->getUser('admin')->getId()]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private static function usernames(array $rows): array
    {
        return array_column($rows, 'username');
    }

    public function testSingleSearchMatchesPrefixesOfNamesAndSkipsHrAndAnonymousUsers(): void
    {
        $this->person('w6s_sing_user', 'Zita', 'Qqq');
        $this->person('w6s_other', 'w6s_sing_first', 'Qqq');
        $this->person('w6s_third', 'Aaa', 'w6s_sing_last');
        $this->person('w6s_sing_drh', 'Aaa', 'Qqq', null, 4);
        $this->person('w6s_sing_anon', 'Aaa', 'Qqq', null, 6);
        $this->person('w6s_nomatch', 'Aaa', 'Qqq');

        $rows = SessionManager::searchUsersToSubscribeToSessionCourse('single', 'w6s_sing', [], self::NO_URL, false);

        self::assertSame(['w6s_other', 'w6s_sing_user', 'w6s_third'], self::usernames($rows));
        self::assertSame(['id', 'username', 'lastname', 'firstname', 'official_code'], array_keys($rows[0]));
    }

    public function testSingleSearchReturnsAtMostElevenRowsAndTypedWildcardsMatchThemselves(): void
    {
        for ($i = 0; $i < 13; ++$i) {
            $this->person(\sprintf('w6s_many_%02d', $i), 'Aaa', 'Qqq');
        }

        self::assertCount(11, SessionManager::searchUsersToSubscribeToSessionCourse('single', 'w6s_many', [], self::NO_URL, false));
        self::assertSame([], SessionManager::searchUsersToSubscribeToSessionCourse('single', 'w6s_%', [], self::NO_URL, false));
        self::assertSame([], SessionManager::searchUsersToSubscribeToSessionCourse('single', 'w6s_many_0_', [], self::NO_URL, false));
    }

    public function testMultipleSearchUsesTheLastNameAndLeavesTheRegisteredStudentsOut(): void
    {
        $in = $this->person('w6s_mult_in', 'Bob', 'W6sMult');
        $this->person('w6s_mult_out', 'Ann', 'W6sMult');
        $this->person('w6s_mult_by_first', 'W6sMult', 'Zzz');

        $rows = SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sMult', [$in->getId()], self::NO_URL, false);

        self::assertSame(['w6s_mult_out'], self::usernames($rows));
        self::assertCount(2, SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sMult', [], self::NO_URL, false));
    }

    public function testSearchOrderFollowsTheOfficialCodeSettingThenTheNames(): void
    {
        $this->person('w6s_ord_a', 'Aaa', 'W6sOrd', 'Z9');
        $this->person('w6s_ord_b', 'Bbb', 'W6sOrd', 'A1');
        $this->person('w6s_ord_c', 'Ccc', 'W6sOrd', null);

        self::assertSame(
            ['w6s_ord_a', 'w6s_ord_b', 'w6s_ord_c'],
            self::usernames(SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sOrd', [], self::NO_URL, false))
        );
        self::assertSame(
            ['w6s_ord_c', 'w6s_ord_b', 'w6s_ord_a'],
            self::usernames(SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sOrd', [], self::NO_URL, true))
        );
    }

    public function testSearchIsScopedToTheAccessUrlAndToTheUsersOfTheSessionAdminThatCreatedThem(): void
    {
        $user = $this->person('w6s_scope_user', 'Aaa', 'W6sScope');

        self::assertCount(1, SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sScope', [], $this->urlId(), false));
        self::assertSame([], SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sScope', [], self::OTHER_URL, false));

        $creator = 424242;
        $this->conn()->executeStatement('UPDATE user SET creator_id = ? WHERE id = ?', [$creator, $user->getId()]);
        self::assertCount(1, SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sScope', [], self::NO_URL, false, $creator));
        self::assertSame([], SessionManager::searchUsersToSubscribeToSessionCourse('multiple', 'W6sScope', [], self::NO_URL, false, $creator + 100000));
    }

    public function testAnySessionSearchKeepsOnlyUsersWithoutAnySessionRelationInAnyRole(): void
    {
        $session = $this->createSession('w6s_any_session');
        $free = $this->person('w6s_any_free', 'Aaa', 'Qqq');
        $student = $this->person('w6s_any_student', 'Aaa', 'Qqq');
        $coach = $this->person('w6s_any_coach', 'Aaa', 'Qqq');
        $this->subscribe($session, $student, 0);
        $this->subscribe($session, $coach, 3);

        $names = self::usernames(SessionManager::searchUsersToSubscribeToSessionCourse('any_session', 'x', [$free->getId()], self::NO_URL, false));

        self::assertContains('w6s_any_free', $names, 'the exclusion list only applies to the "multiple" search');
        self::assertNotContains('w6s_any_student', $names);
        self::assertNotContains('w6s_any_coach', $names);
    }

    public function testUnknownSearchTypeFindsNothing(): void
    {
        self::assertSame([], SessionManager::searchUsersToSubscribeToSessionCourse('bogus', 'a', [], self::NO_URL, false));
    }

    public function testStudentsOfTheCourseOfASessionAndRegistrationsToCourse(): void
    {
        $course = $this->createCourse('w6s_course');
        $session = $this->createSession('w6s_sess');
        $other = $this->createSession('w6s_sess_other');
        $student = $this->person('w6s_reg_student', 'Aaa', 'Qqq');
        $subscribedOnly = $this->person('w6s_reg_subscribed_only', 'Aaa', 'Qqq');
        $coach = $this->person('w6s_reg_coach', 'Aaa', 'Qqq');
        $elsewhere = $this->person('w6s_reg_elsewhere', 'Aaa', 'Qqq');
        $this->subscribe($session, $student, 0);
        $this->subscribe($session, $subscribedOnly, 0);
        $this->subscribe($session, $coach, 0);
        $this->register($session, $course, $student, 0);
        $this->register($session, $course, $coach, 2);
        $this->register($other, $course, $elsewhere, 0);
        $this->subscribe($other, $elsewhere, 0);

        // Subscribed to the session as a student AND registered in the course, whatever the course status.
        self::assertSame(
            [$student->getId(), $coach->getId()],
            SessionManager::getSessionStudentIdsInCourse($session->getId(), $course->getId())
        );
        // Registered in the course of the session as a student.
        self::assertSame([$student->getId()], SessionManager::getCourseStudentIdsOfSession($session->getId(), $course->getId()));
    }

    public function testDeleteUsersFromSessionCourseOnlyTouchesTheListedUsersOfThatSessionAndCourse(): void
    {
        $course = $this->createCourse('w6s_del_course');
        $otherCourse = $this->createCourse('w6s_del_course2');
        $session = $this->createSession('w6s_del_sess');
        $otherSession = $this->createSession('w6s_del_sess2');
        $a = $this->person('w6s_del_a', 'Aaa', 'Qqq');
        $b = $this->person('w6s_del_b', 'Aaa', 'Qqq');
        $this->subscribe($session, $a, 0);
        foreach ([[$session, $course, $a], [$session, $course, $b], [$session, $otherCourse, $a], [$otherSession, $course, $a]] as [$s, $c, $u]) {
            $this->register($s, $c, $u);
        }

        SessionManager::deleteUsersFromSessionCourse($session->getId(), $course->getId(), [$a->getId()]);
        SessionManager::deleteUsersFromSessionCourse($session->getId(), $course->getId(), []);

        self::assertSame([$b->getId()], SessionManager::getCourseStudentIdsOfSession($session->getId(), $course->getId()));
        self::assertSame([$a->getId()], SessionManager::getCourseStudentIdsOfSession($session->getId(), $otherCourse->getId()));
        self::assertSame([$a->getId()], SessionManager::getCourseStudentIdsOfSession($otherSession->getId(), $course->getId()));
        self::assertSame(1, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ?', [$session->getId(), $a->getId()]));
    }

    public function testPickerListsCombineTheSessionSubscriptionAndTheCourseRegistration(): void
    {
        $course = $this->createCourse('w6s_pick_course');
        $session = $this->createSession('w6s_pick_sess');
        $in = $this->person('w6s_pick_in', 'Aaa', 'W6sPick');
        $notIn = $this->person('w6s_pick_not_in', 'Bbb', 'W6sPick');
        $drh = $this->person('w6s_pick_drh', 'Ccc', 'W6sPick', null, 4);
        $this->subscribe($session, $in, 0);
        $this->subscribe($session, $drh, 0);
        $this->register($session, $course, $in);
        $this->register($session, $course, $drh);

        $registered = SessionManager::getSessionCourseStudentsForPicker($session->getId(), $course->getId(), self::NO_URL, false);
        self::assertSame(['w6s_pick_in'], array_values(array_intersect(self::usernames($registered), ['w6s_pick_in', 'w6s_pick_drh'])));
        self::assertSame($session->getId(), $registered[array_search('w6s_pick_in', self::usernames($registered), true)]['session_id']);
        self::assertSame([], SessionManager::getSessionCourseStudentsForPicker($session->getId(), $course->getId(), self::OTHER_URL, false));

        $all = SessionManager::getUsersWithSessionSubscription($session->getId(), self::NO_URL, false, null);
        $bySession = array_column($all, 'session_id', 'username');
        self::assertSame($session->getId(), $bySession['w6s_pick_in']);
        self::assertNull($bySession['w6s_pick_not_in']);
        self::assertArrayNotHasKey('w6s_pick_drh', $bySession);

        $filtered = SessionManager::getUsersWithSessionSubscription($session->getId(), self::NO_URL, false, [$notIn->getId()]);
        self::assertSame(['w6s_pick_not_in'], self::usernames($filtered));
        self::assertSame([], SessionManager::getUsersWithSessionSubscription($session->getId(), self::NO_URL, false, []));
        self::assertSame([], SessionManager::getUsersWithSessionSubscription($session->getId(), self::OTHER_URL, false, null));
    }

    public function testPickerListsLeaveSoftDeletedUsersOut(): void
    {
        $course = $this->createCourse('w6s_softdel_course');
        $session = $this->createSession('w6s_softdel_sess');
        $kept = $this->person('w6s_softdel_kept', 'Aaa', 'W6sSoft');
        $gone = $this->person('w6s_softdel_gone', 'Bbb', 'W6sSoft');
        foreach ([$kept, $gone] as $user) {
            $this->subscribe($session, $user, 0);
            $this->register($session, $course, $user);
        }
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$gone->getId()]);

        $registered = SessionManager::getSessionCourseStudentsForPicker($session->getId(), $course->getId(), self::NO_URL, false);
        self::assertSame(['w6s_softdel_kept'], array_values(array_intersect(self::usernames($registered), ['w6s_softdel_kept', 'w6s_softdel_gone'])));
        $all = SessionManager::getUsersWithSessionSubscription($session->getId(), self::NO_URL, false, null);
        self::assertSame(['w6s_softdel_kept'], array_values(array_intersect(self::usernames($all), ['w6s_softdel_kept', 'w6s_softdel_gone'])));
        self::assertSame([], SessionManager::getUsersWithSessionSubscription($session->getId(), self::NO_URL, false, [$gone->getId()]));
    }

    public function testExportRowsAreOnePerGeneralCoachWithFormattedDatesAndScopedToTheUrl(): void
    {
        $coach = $this->person('w6s_exp_coach', 'Aaa', 'Qqq');
        $session = $this->createSession('w6s_exp_sess');
        $noCoach = $this->createSession('w6s_exp_nocoach');
        $this->conn()->executeStatement(
            'UPDATE session SET access_start_date = ?, access_end_date = NULL, visibility = 2 WHERE id = ?',
            ['2030-01-02 03:04:05', $session->getId()]
        );
        $this->subscribe($session, $coach, 3);
        $this->subscribe($session, $this->person('w6s_exp_student', 'Aaa', 'Qqq'), 0);

        // createSession() already gives the session its general coach (the admin): one row per coach.
        $this->conn()->executeStatement('DELETE FROM session_rel_user WHERE relation_type = 3 AND session_id IN (?, ?) AND user_id <> ?', [$session->getId(), $noCoach->getId(), $coach->getId()]);

        $one = SessionManager::getSessionsForExport($session->getId(), self::NO_URL);
        self::assertCount(1, $one);
        self::assertSame(
            ['id' => $session->getId(), 'title' => 'w6s_exp_sess', 'username' => 'w6s_exp_coach', 'access_start_date' => '2030-01-02 03:04:05', 'access_end_date' => '', 'visibility' => 2, 'session_category_id' => null],
            $one[0]
        );
        self::assertCount(1, SessionManager::getSessionsForExport($session->getId(), $this->urlId()), 'the session of the current URL is exported');
        self::assertSame([], SessionManager::getSessionsForExport($session->getId(), self::OTHER_URL));
        self::assertSame([], SessionManager::getSessionsForExport($noCoach->getId(), self::NO_URL), 'a session without general coach is not exported');
        self::assertContains($session->getId(), array_column(SessionManager::getSessionsForExport(0, self::NO_URL), 'id'));
    }

    public function testExportCoursesUsersAndCoachesAreListedOnce(): void
    {
        $course = $this->createCourse('w6s_expc_course');
        $session = $this->createSession('w6s_expc_sess');
        $other = $this->createSession('w6s_expc_other');
        $a = $this->person('w6s_expc_a', 'Aaa', 'Qqq');
        $b = $this->person('w6s_expc_b', 'Aaa', 'Qqq');
        $c = $this->person('w6s_expc_c', 'Aaa', 'Qqq');
        $coach = $this->person('w6s_expc_coach', 'Aaa', 'Qqq');
        foreach ([$a, $b] as $student) {
            $this->subscribe($session, $student, 0);
            $this->register($session, $course, $student);
        }
        $this->register($session, $course, $c); // registered in the course, not subscribed to the session
        $this->register($session, $course, $coach, 2);
        $this->subscribe($session, $coach, 3);
        $this->subscribe($other, $a, 0);

        // The course appears once however many users are registered in it.
        self::assertSame([['code' => $course->getCode(), 'c_id' => $course->getId()]], SessionManager::getSessionCoursesForExport($session->getId()));
        self::assertSame(['w6s_expc_a', 'w6s_expc_b'], SessionManager::getSessionStudentUsernames($session->getId()));
        self::assertSame(['w6s_expc_a', 'w6s_expc_b'], SessionManager::getSessionCourseStudentUsernames($session->getId(), $course->getId()));
        self::assertSame(['w6s_expc_coach'], SessionManager::getSessionCourseCoachUsernames($session->getId(), $course->getId()));
        self::assertSame([], SessionManager::getSessionCoursesForExport($other->getId()));
    }

    public function testSessionSelectListsTheSessionsByTitleOfTheUrl(): void
    {
        $this->createSession('w6s_sel_b');
        $this->createSession('w6s_sel_a');

        $titles = array_values(array_filter(array_column(SessionManager::getSessionTitlesForSelect(self::NO_URL), 'title'), static fn (string $t): bool => str_starts_with($t, 'w6s_sel_')));
        self::assertSame(['w6s_sel_a', 'w6s_sel_b'], $titles);
        self::assertSame([], SessionManager::getSessionTitlesForSelect(self::OTHER_URL));
    }
}
