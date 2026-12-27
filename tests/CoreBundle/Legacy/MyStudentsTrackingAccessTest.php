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
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tracking;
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
 * Follow-up round 4: round 3's consolidated rule itself had five narrower gaps: (1) $studentIsInCourse(), when a
 * session was named, accepted ANY base-course enrollment regardless of session (is_user_subscribed_in_course()
 * checks the session-less course_user table first, unconditionally) instead of the exact (session, course,
 * user) row; (2) the no-session HRM course check used MySpace::isCourseManagedByUser(), which also matches
 * through a session relation -- too broad when no session was named to check that relation against; (3)
 * $actorManagesSession() accepted a course-coach relation (scoped to ONE course within a session) as proof of a
 * session-WIDE role; (4) the overview-list's own $courses lookup used isset() against a plain (not
 * course-id-keyed) list, silently testing an array INDEX instead of a course id; (5) $drh_can_access_all_courses
 * used the bare, platform-wide api_is_student_boss() role check instead of verifying boss-of-THIS-student.
 * Fixed by: requiring an exact SessionManager::getCourseSubscriptionsOfUser() row for (1); replacing the broad
 * course check with CourseManager::isUserSubscribedInCourseAsDrh() (a direct course relation only) for (2);
 * rebuilding $actorManagesSession() from Session::hasUserInSession()/hasUserAsHrManager() (general coach,
 * session admin, HRM only) for (3); keying/casting the course-id lists and using in_array(..., true) for (4);
 * and computing $isBossOfStudent once (api_is_student_boss() AND an actual boss relation to THIS studentId) and
 * reusing it everywhere a boss bypass is granted for (5).
 *
 * Follow-up round 5: the overview-list's own $courses_in_session_by_coach building (separate from the
 * $isAuthorizedForScope() rule above, which only gates the single-student tracking page itself) had the same
 * class of bug as round 4's claim 4, one level down: it recorded "the actor manages SOME course of session S"
 * (isset($courses_in_session_by_coach[$sessionId])) and then listed EVERY course of that session the student is
 * in, never checking that the SPECIFIC course ($row['c_id']) was one the actor actually coaches -- a coach of
 * course A in session S also got course B of session S in their overview. Fixed by building
 * $courses_in_session_by_coach as session id => int[] of course ids the actor is SPECIFICALLY authorized for
 * (normalizing Tracking::get_courses_followed_by_coach()'s course CODES to ids via api_get_course_info(), since
 * Tracking::get_courses_list_from_session() already returns c_id), and checking
 * in_array((int) $row['c_id'], $courses_in_session_by_coach[$row['session_id']] ?? [], true) instead of the
 * session-level isset(). The two authorization paths (session admin/HRM's "every course of the session", and the
 * coach's "only the course(s) coached") are merged (array_unique+array_merge) rather than one overwriting the
 * other, so a session admin who is also listed as coach of one course keeps the broader visibility they are
 * separately entitled to.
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
     * student just by changing cid -- Session::hasUserInSession() (what $actorManagesSession() now calls for a
     * named session) must say so only for the session actually managed, and Session::hasCourse() (what
     * $courseBelongsToSession() calls) must say so only for the course actually inside it.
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

        self::assertTrue($managedSession->hasUserInSession($sessionAdmin, SessionEntity::SESSION_ADMIN));
        self::assertTrue($managedSession->hasCourse($managedCourse));
        self::assertFalse(
            $otherSession->hasUserInSession($sessionAdmin, SessionEntity::SESSION_ADMIN),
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
            $managedSession->hasUserInSession($sessionAdmin, SessionEntity::SESSION_ADMIN),
            'sanity check: the admin manages session A, which the shared course also belongs to'
        );
        self::assertFalse(
            $unmanagedSession->hasUserInSession($sessionAdmin, SessionEntity::SESSION_ADMIN),
            'the admin must not manage session B: a shared course must not bridge access into it'
        );
    }

    /**
     * Round 4, claim 5's exact scenario: a student boss who holds the role platform-wide, but is NOT boss of
     * THIS SPECIFIC student, must be denied the "all courses" overview bypass -- api_is_student_boss() alone
     * (what $drh_can_access_all_courses used to check) says nothing about a relationship to this student.
     */
    public function testStudentBossNotOfThisStudentIsDeniedAllCoursesAccess(): void
    {
        $boss = $this->createUser('ms03_boss_unrelated', '', '', 'ROLE_STUDENT_BOSS');
        $unrelatedStudent = $this->createUser('ms03_student_h');

        $bossIds = array_column(UserManager::getStudentBossList($unrelatedStudent->getId()), 'boss_id');

        self::assertNotContains(
            $boss->getId(),
            $bossIds,
            'holding the student-boss role platform-wide must not, on its own, grant "all courses" access to '
            .'an arbitrary student -- a real boss relation to THIS student is required'
        );
    }

    /**
     * Round 5's exact scenario: a coach of ONE course of a session must not reach a DIFFERENT course of the
     * SAME session in the overview just because the session itself is "known" to them --
     * Tracking::get_courses_followed_by_coach() (what $courses_in_session_by_coach now normalizes to course ids)
     * must report ONLY the course(s) actually coached, never every course of the session.
     */
    public function testCoachOfOneCourseInASessionIsNotFollowedByCoachForAnotherCourseOfTheSameSession(): void
    {
        $coach = $this->createUser('ms03_coach_a_only');
        $session = $this->createSession('ms05 session with two courses');
        $coachedCourse = $this->createCourse('ms05 coached course a');
        $otherCourse = $this->createCourse('ms05 other course b');
        $session->addCourse($coachedCourse);
        $session->addCourse($otherCourse);
        $session->addUserInCourse(SessionEntity::COURSE_COACH, $coach, $coachedCourse);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $coachedCourseCodes = Tracking::get_courses_followed_by_coach($coach->getId(), $session->getId());

        self::assertContains(
            $coachedCourse->getCode(),
            $coachedCourseCodes,
            'sanity check: the coach does follow the course they were actually made coach of'
        );
        self::assertNotContains(
            $otherCourse->getCode(),
            $coachedCourseCodes,
            'a coach of one course of a session must not be reported as following a DIFFERENT, uncoached course '
            .'of that same session -- that is the data the overview-list filter relies on to scope access'
        );
    }

    /**
     * Pins, by source, that the overview-list's course filter checks the SPECIFIC course id (not just the
     * session) and that the session-admin/HRM and coach authorization paths are merged, not overwritten.
     */
    public function testOverviewListCourseFilterIsScopedPerCourseAndMergesBothAuthorizationPaths(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/myStudents.php');
        self::assertNotSame('', $source, 'myStudents.php is missing');

        self::assertStringContainsString(
            'in_array((int) $row[\'c_id\'], $courses_in_session_by_coach[$row[\'session_id\']] ?? [], true)',
            $source,
            'the overview-list filter must check the SPECIFIC course id the student row names, not merely that '
            .'the actor is known to manage something in that session'
        );
        self::assertStringNotContainsString(
            'isset($courses_in_session_by_coach[$row[\'session_id\']])',
            $source,
            'the old session-only isset() check (true as soon as the actor coaches ANY course of the session) '
            .'must be gone'
        );
        self::assertSame(
            2,
            substr_count($source, '$courses_in_session_by_coach[$sid] = array_values(array_unique('),
            '$courses_in_session_by_coach must be assigned through array_unique(array_merge(...)) in BOTH the '
            .'session-admin/HRM branch and the coach branch, so one merges into the other instead of overwriting it'
        );
        self::assertSame(
            2,
            substr_count($source, 'array_merge($courses_in_session_by_coach[$sid] ?? [], '),
            'both branches must merge into the EXISTING list for that session id, not overwrite it'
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
            'CourseManager::isUserSubscribedInCourseAsDrh($actorId, [\'real_id\' => $targetCourse->getId()])',
            $source,
            'with no session named, only a DIRECT course relation must count for HRM -- not a relation that only '
            .'comes from managing some other session containing the course'
        );
        self::assertStringContainsString(
            '$targetSession->hasUserInSession($actorUser, SessionEntity::SESSION_ADMIN)',
            $source,
            'a session admin must be checked against the SPECIFIC named session'
        );
        self::assertStringContainsString(
            '$targetSession->hasUserInSession($actorUser, SessionEntity::DRH)',
            $source,
            'an HRM must be checked against the SPECIFIC named session, as a session-wide role'
        );

        $actorManagesSessionStart = strpos($source, '$actorManagesSession = static function');
        $actorManagesSessionEnd = strpos($source, '};', (int) $actorManagesSessionStart);
        self::assertIsInt($actorManagesSessionStart);
        self::assertIsInt($actorManagesSessionEnd);
        self::assertStringNotContainsString(
            'get_sessions_coached_by_user',
            substr($source, $actorManagesSessionStart, $actorManagesSessionEnd - $actorManagesSessionStart),
            '$actorManagesSession() must not accept a course-coach relation (scoped to one course within a '
            .'session) as proof of a session-WIDE role -- it is authorized per course instead, through '
            .'$actorManagesCourse()\'s own coach check'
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
            '$targetSessionId === (int) $subscription[\'session_id\']'."\n"
            .'            && $targetCourse->getId() === (int) $subscription[\'c_id\']',
            $source,
            'when a session is named, the student must be checked against the EXACT (session, course, user) '
            .'row, not just "subscribed to this course somewhere" (which a base-course enrollment, unrelated '
            .'to the named session, would otherwise satisfy)'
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
            'drh_can_access_all_courses = $isGlobalAdmin || $isBossOfStudent;',
            $source,
            'HRM/session admin must go through the per-course/per-session filtering below instead of seeing '
            .'every course of the student unconditionally, and a student boss must be checked against the '
            .'SPECIFIC student (not the bare, platform-wide api_is_student_boss() role check)'
        );
        self::assertStringContainsString(
            '$isBossOfStudent = api_is_student_boss()'."\n"
            .'    && in_array($actorId, array_map(\'intval\', array_column(UserManager::getStudentBossList($studentId), \'boss_id\')), true);',
            $source,
            '$isBossOfStudent must verify the actor is boss of THIS SPECIFIC student, not just hold the role'
        );
        self::assertStringContainsString(
            '$tracksThisStudent ='."\n".'        $isBossOfStudent',
            $source,
            '$isBossOfStudent must also be reused by the main gate, not recomputed'
        );
        self::assertStringContainsString(
            'in_array((int) $row[\'c_id\'], $courses, true)',
            $source,
            'the course-id lookup must use in_array() against a course-id list, not isset() against a list that '
            .'is not keyed by course id (which would test an array INDEX instead)'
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
                'SELECT session_id FROM session_rel_course_rel_user WHERE user_id = :id',
                ['id' => $studentId]
            ),
            'session_id'
        );
    }

}
