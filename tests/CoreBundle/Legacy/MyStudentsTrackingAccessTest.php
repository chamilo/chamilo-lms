<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use CourseManager;
use Database;
use MySpace;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use UserManager;

/**
 * legacy-admin-03: myStudents.php used to grant ANY student boss, HRM user or session admin access to ANY
 * student's tracking page ($hasWideTrackingScope included api_is_student_boss()/api_is_drh()/api_is_session_admin()
 * unconditionally, with no check that the requested ?student=N id was actually one of their followed/managed
 * learners), and the one ownership check that did exist (the HRM "followed user" check) ran AFTER the whole
 * action switch -- so export_to_pdf and the GET-only add_work_time/remove_work_time actions executed before any
 * ownership check at all.
 *
 * The fix: the page-access gate now requires, for every non-global-admin role, an actual relationship to the
 * requested student -- UserManager::isTeacherOfStudent()/Tracking::is_allowed_to_coach_student() (unchanged),
 * a boss relation via UserManager::getStudentBossList() (student boss), or, for HRM/session admin, a relationship
 * that also covers the SPECIFIC course (cid) or session (sid) this request names, via
 * MySpace::isCourseManagedByUser() (named course), SessionManager::getSessionsForAdmin()/getSessionFollowedByDrh()
 * (named session), falling back to the broader "manages/follows some course or session of this student" only when
 * no course/session is named at all -- and runs before the action switch.
 *
 * Follow-up round 2: a first version of this fix left two gaps a review caught: (1) $canEditWorkingTime still
 * bypassed unconditionally for ANY session admin/HRM/student boss via the old $hasWideTrackingScope, regardless
 * of whether they managed the course actually being edited; (2) the session-admin/HRM branches above proved the
 * actor manages/follows SOME course or session of the student, never that it was the SPECIFIC one named by
 * cid/sid -- so a session admin managing session A could still reach session B's data of the same student by
 * changing sid, or export session B's report via export_to_pdf/export_one_session_row's separate
 * session_to_export parameter.
 *
 * Follow-up round 3: round 2's fix (MySpace::isCourseManagedByUser($course, ...) directly in the course branch)
 * still had two holes a further review caught: (a) it proved the actor manages the named course, but never that
 * the STUDENT is actually enrolled in it -- an actor who manages course A could view tracking for a student with
 * no relation to course A at all, as long as cid named course A; (b) when cid AND sid were both given, only the
 * course was checked -- the specific sid was never validated, so a course relation in session X could satisfy a
 * request for session Y of the same course. The whole scoping logic was consolidated into one shared rule,
 * $isAuthorizedForScope() (built from $actorManagesCourse()/$actorManagesSession()/$studentIsInCourse()/
 * $studentIsInSession()), that every scope-specific gate on the page now calls: the tracking gate itself,
 * $canEditWorkingTime, and $isAuthorizedForSession() (for session_to_export). It requires BOTH that the actor
 * manages the specific course/session named AND that the student is actually enrolled in it -- a relationship to
 * the student through a different course/session is never enough once a specific one is named. The broad
 * "teacher/coach of the student via ANY course" checks (UserManager::isTeacherOfStudent(),
 * Tracking::is_allowed_to_coach_student()) were removed from the course/session-specific branches for the same
 * reason (a teacher of the student in course X must not satisfy a check scoped to course/session Y) and are now
 * used only in the no-cid/no-sid fallback, where there is no specific scope to check against.
 * $drh_can_access_all_courses (the overview-list filter) was also scoped down to admin/student-boss only, for
 * the same reason as $canEditWorkingTime: HRM/session admin must go through the existing per-course/per-session
 * filtering below it instead of seeing every course of the student unconditionally.
 *
 * This test exercises the exact functions/expressions the page's gate composes, with real relationship data,
 * rather than executing the whole procedural page (impractical: it renders a full HTML report). A separate
 * source-pinning test below confirms the gate is actually wired before the switch and that the CSRF check was
 * added to both actions.
 */
final class MyStudentsTrackingAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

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
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        self::getContainer()->get('security.token_storage')->setToken(null);
        parent::tearDown();
    }

    private function loginAs(User $user): User
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        self::getContainer()->get('security.token_storage')->setToken($token);
        ChamiloSession::write('_user', ['id' => $user->getId()]);

        return $user;
    }

    /**
     * A student boss with zero assigned learners must not be treated as managing an arbitrary student: this is
     * what $hasWideTrackingScope's unconditional api_is_student_boss() used to allow.
     */
    public function testStudentBossWithNoAssignedLearnersIsDenied(): void
    {
        $boss = $this->createUser('ms03_boss_none', '', '', 'ROLE_STUDENT_BOSS');
        $student = $this->createUser('ms03_student_a');

        $bossIds = array_column(UserManager::getStudentBossList($student->getId()), 'boss_id');

        self::assertNotContains($boss->getId(), $bossIds);
    }

    /**
     * Positive path: a student boss who actually manages the learner must still be allowed.
     */
    public function testStudentBossWhoManagesTheLearnerIsAllowed(): void
    {
        $boss = $this->createUser('ms03_boss_owns');
        $student = $this->createUser('ms03_student_b');
        $em = $this->getEntityManager();
        $em->persist(
            (new UserRelUser())
                ->setUser($student)
                ->setFriend($boss)
                ->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS)
        );
        $em->flush();

        $bossIds = array_column(UserManager::getStudentBossList($student->getId()), 'boss_id');

        self::assertContains($boss->getId(), $bossIds);
    }

    /**
     * An HRM user who does not follow the target student must be denied -- this closes the ordering bug where
     * the only HRM ownership check in the page ran after the action switch.
     */
    public function testHrmNotFollowingTheTargetIsDenied(): void
    {
        $hrm = $this->createUser('ms03_hrm_none', '', '', 'ROLE_HR');
        $student = $this->createUser('ms03_student_c');

        self::assertFalse(UserManager::is_user_followed_by_drh((int) $student->getId(), (int) $hrm->getId()));
    }

    public function testHrmFollowingTheTargetIsAllowed(): void
    {
        $hrm = $this->createUser('ms03_hrm_follows', '', '', 'ROLE_HR');
        $student = $this->createUser('ms03_student_d');
        $em = $this->getEntityManager();
        $em->persist(
            (new UserRelUser())
                ->setUser($student)
                ->setFriend($hrm)
                ->setRelationType(UserRelUser::USER_RELATION_TYPE_RRHH)
        );
        $em->flush();

        self::assertTrue(UserManager::is_user_followed_by_drh((int) $student->getId(), (int) $hrm->getId()));
    }

    /**
     * A session admin managing session A must not reach a student only enrolled in an unrelated session B --
     * same intersection myStudents.php now computes between the admin's managed sessions and the student's own.
     */
    public function testSessionAdminWithNoManagedSessionOverlapIsDenied(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_none', '', '', 'ROLE_SESSION_MANAGER');
        $managedSession = $this->createSession('ms03 managed session a');
        $managedSession->addSessionAdmin($sessionAdmin);
        $this->getEntityManager()->persist($managedSession);

        $otherSession = $this->createSession('ms03 other session b');
        $course = $this->createCourse('ms03 course b');
        $otherSession->addCourse($course);
        $otherSession->addUserInSession(SessionEntity::STUDENT, $student = $this->createUser('ms03_student_e'));
        $otherSession->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($otherSession);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);
        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        $studentSessionIds = $this->getStudentSessionIds((int) $student->getId());

        self::assertSame([], array_intersect($managedSessionIds, $studentSessionIds));
    }

    public function testSessionAdminManagingTheStudentsSessionIsAllowed(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_owns', '', '', 'ROLE_SESSION_MANAGER');
        $session = $this->createSession('ms03 managed session c');
        $session->addSessionAdmin($sessionAdmin);
        $course = $this->createCourse('ms03 course c');
        $session->addCourse($course);
        $session->addUserInSession(SessionEntity::STUDENT, $student = $this->createUser('ms03_student_f'));
        $session->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);
        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        $studentSessionIds = $this->getStudentSessionIds((int) $student->getId());

        self::assertNotEmpty(array_intersect($managedSessionIds, $studentSessionIds));
    }

    /**
     * Follow-up: a session admin managing session A must not reach a DIFFERENT session B's course of the same
     * student just by changing cid -- MySpace::isCourseManagedByUser() (what the page's gate now calls for a
     * named course) must say so only for the course actually inside the managed session.
     */
    public function testSessionAdminCourseSpecificCheckDeniesAnUnmanagedSessionsCourse(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_course_none', '', '', 'ROLE_SESSION_MANAGER');
        $managedSession = $this->createSession('ms03 managed session course-check a');
        $managedSession->addSessionAdmin($sessionAdmin);
        $managedCourse = $this->createCourse('ms03 managed course a');
        $managedSession->addCourse($managedCourse);

        $otherSession = $this->createSession('ms03 other session course-check b');
        $otherCourse = $this->createCourse('ms03 other course b');
        $otherSession->addCourse($otherCourse);
        $student = $this->createUser('ms03_student_g');
        $managedSession->addUserInSession(SessionEntity::STUDENT, $student);
        $managedSession->addUserInCourse(SessionEntity::STUDENT, $student, $managedCourse);
        $otherSession->addUserInSession(SessionEntity::STUDENT, $student);
        $otherSession->addUserInCourse(SessionEntity::STUDENT, $student, $otherCourse);
        $this->getEntityManager()->persist($managedSession);
        $this->getEntityManager()->persist($otherSession);
        $this->getEntityManager()->flush();

        self::assertTrue(MySpace::isCourseManagedByUser($managedCourse, $sessionAdmin));
        self::assertFalse(
            MySpace::isCourseManagedByUser($otherCourse, $sessionAdmin),
            'the student being enrolled in both sessions must not leak the unmanaged one\'s course'
        );
    }

    /**
     * Follow-up: the same gap, but for a session named directly (no course): a session admin managing session A
     * must not match a session_to_export/sid naming session B of the same student.
     */
    public function testSessionAdminSessionSpecificCheckDeniesAnUnmanagedSession(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_session_none', '', '', 'ROLE_SESSION_MANAGER');
        $managedSession = $this->createSession('ms03 managed session-check a');
        $managedSession->addSessionAdmin($sessionAdmin);
        $otherSession = $this->createSession('ms03 other session-check b');
        $this->getEntityManager()->persist($managedSession);
        $this->getEntityManager()->persist($otherSession);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);
        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');

        self::assertContains((int) $managedSession->getId(), $managedSessionIds);
        self::assertNotContains(
            (int) $otherSession->getId(),
            $managedSessionIds,
            'session_to_export must be checked against the SPECIFIC session named, not just any managed session'
        );
    }

    /**
     * Round 3, claim 1's exact scenario: a teacher managing a course is not enough on its own -- the requested
     * student must actually be enrolled in it, or a teacher of course A could view tracking for a student who
     * has nothing to do with course A, as long as cid names course A.
     */
    public function testCourseManagedByActorButStudentNotEnrolledIsDenied(): void
    {
        $teacher = $this->createUser('ms03_teacher_strict', '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('ms03 course strict teacher');
        $course->addSubscriptionForUser($teacher, 0, '', CourseRelUser::TEACHER);
        $this->getEntityManager()->persist($course);
        $this->getEntityManager()->flush();

        $unrelatedStudent = $this->createUser('ms03_student_unrelated');

        self::assertTrue(
            CourseManager::isCourseTeacher($teacher->getId(), $course->getId()),
            'sanity check: the actor genuinely manages this course'
        );
        self::assertFalse(
            CourseManager::is_user_subscribed_in_course($unrelatedStudent->getId(), $course->getCode(), false, 0),
            'managing the course must not be enough on its own: the student must actually be enrolled in it'
        );
    }

    /**
     * Round 3, claim 2's exact scenario: a session admin managing session A must not reach a DIFFERENT
     * session B's data of the same course just because the course happens to also belong to session B --
     * $actorManagesCourse() must require the actor to manage the SPECIFIC session named, not merely some
     * other session containing the same course.
     */
    public function testSharedCourseInAnUnmanagedSessionIsDenied(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_shared_course', '', '', 'ROLE_SESSION_MANAGER');
        $managedSession = $this->createSession('ms03 managed session shared-course a');
        $managedSession->addSessionAdmin($sessionAdmin);
        $unmanagedSession = $this->createSession('ms03 unmanaged session shared-course b');

        $sharedCourse = $this->createCourse('ms03 shared course');
        $managedSession->addCourse($sharedCourse);
        $unmanagedSession->addCourse($sharedCourse);

        $student = $this->createUser('ms03_student_shared_course');
        $unmanagedSession->addUserInSession(SessionEntity::STUDENT, $student);
        $unmanagedSession->addUserInCourse(SessionEntity::STUDENT, $student, $sharedCourse);
        $this->getEntityManager()->persist($managedSession);
        $this->getEntityManager()->persist($unmanagedSession);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);

        self::assertTrue(
            MySpace::isCourseManagedByUser($sharedCourse, $sessionAdmin),
            'sanity check: the course is reachable through the session the admin DOES manage'
        );
        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        self::assertNotContains(
            (int) $unmanagedSession->getId(),
            $managedSessionIds,
            'the admin must not manage session B: a shared course must not bridge access into it'
        );
    }

    /**
     * Pins, by source, that the per-student ownership gate runs before the action switch (closing the ordering
     * bug) and that add_work_time/remove_work_time now require the page's own CSRF token.
     */
    public function testAccessGateRunsBeforeTheActionSwitchAndWorkingTimeActionsCheckTheToken(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/myStudents.php');
        self::assertNotSame('', $source, 'myStudents.php is missing');

        self::assertStringContainsString(
            'UserManager::getStudentBossList($studentId)',
            $source,
            'a student boss must be checked against their actual followed learners'
        );
        self::assertStringContainsString(
            'UserManager::is_user_followed_by_drh($studentId, $actorId)',
            $source,
            'an HRM must be checked against their actual followed learners'
        );
        self::assertStringContainsString(
            'MySpace::isCourseManagedByUser($targetCourse, $actorUser)',
            $source,
            'HRM/session admin must be checked against the SPECIFIC named course, not just any of their courses'
        );
        self::assertStringContainsString(
            'in_array($targetSessionId, array_column(SessionManager::getSessionsForAdmin($actorId), \'id\'), true)',
            $source,
            'a session admin must be checked against the SPECIFIC named session'
        );
        self::assertStringContainsString(
            '$courseBelongsToSession = static function (Course $targetCourse, int $targetSessionId)',
            $source,
            'a course and session named together must actually belong to each other, or a course shared with an '
            .'unmanaged session could satisfy a check meant to be scoped to the two of them together'
        );
        self::assertStringContainsString(
            '$studentIsInCourse = static function (Course $targetCourse, int $targetSessionId, int $targetStudentId)',
            $source,
            'managing a course must never be enough on its own: the student must actually be enrolled in it'
        );
        self::assertStringContainsString(
            'if (empty($studentId) || (!$isGlobalAdmin && !$tracksThisStudent)) {',
            $source
        );
        self::assertStringContainsString("if (!\$canEditWorkingTime || !Security::check_token('get')) {", $source);
        self::assertStringContainsString(
            '$isAuthorizedForSession = static function (int $id)',
            $source,
            'export_to_pdf/export_one_session_row\'s session_to_export must be re-checked, it is a separate '
            .'parameter from the ambient sid the main gate already validated'
        );
        self::assertSame(
            2,
            substr_count($source, 'if (!$isAuthorizedForSession($sessionToExport)) {'),
            'both export actions that take session_to_export must call the check'
        );
        self::assertStringContainsString(
            '$canEditWorkingTime = $workingTimeEdit'."\n".'    && null !== $course'."\n"
            .'    && ($isGlobalAdmin || $isAuthorizedForScope($course, $sessionId, $studentId));',
            $source,
            '$canEditWorkingTime must scope HRM/session admin to the course they actually manage, not bypass '
            .'unconditionally for the role, and reuse the same $isAuthorizedForScope() rule as the tracking gate'
        );
        self::assertStringNotContainsString(
            'hasWideTrackingScope',
            $source,
            'the old unconditional bypass must be gone, including from $canEditWorkingTime'
        );
        self::assertSame(
            1,
            substr_count($source, 'UserManager::isTeacherOfStudent($actorId, $studentId)'),
            'the broad "any relationship to the student" check must be used only once, in the no-cid/no-sid '
            .'fallback -- never as an alternative inside a course/session-SPECIFIC branch, where a teacher of '
            .'the student via an unrelated course must not satisfy a check scoped to a different course/session'
        );
        self::assertSame(
            1,
            substr_count($source, 'Tracking::is_allowed_to_coach_student($actorId, $studentId)'),
            'same as above, for the coach-of-student check'
        );
        self::assertStringContainsString(
            'drh_can_access_all_courses = $isGlobalAdmin || api_is_student_boss();',
            $source,
            'HRM/session admin must go through the per-course/per-session filtering below instead of seeing '
            .'every course of the student unconditionally'
        );

        $gatePos = strpos($source, 'if (empty($studentId) || (!$isGlobalAdmin && !$tracksThisStudent)) {');
        $switchPos = strpos($source, 'switch ($action) {');
        $addWorkTimePos = strpos($source, "case 'add_work_time':");
        $tokenCheckCount = substr_count($source, "if (!\$canEditWorkingTime || !Security::check_token('get')) {");

        self::assertIsInt($gatePos);
        self::assertIsInt($switchPos);
        self::assertIsInt($addWorkTimePos);
        self::assertGreaterThan($gatePos, $switchPos, 'the ownership gate must run before the action switch');
        self::assertGreaterThan($switchPos, $addWorkTimePos);
        self::assertSame(2, $tokenCheckCount, 'both add_work_time and remove_work_time must check the token');
    }

    /**
     * Same query as myStudents.php.
     */
    private function getStudentSessionIds(int $studentId): array
    {
        return array_column(
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT session_id FROM session_rel_user WHERE user_id = :id
                 UNION SELECT session_id FROM session_rel_course_rel_user WHERE user_id = :id',
                ['id' => $studentId]
            ),
            'session_id'
        );
    }

}
