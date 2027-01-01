<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use CourseManager;
use Database;
use learnpath;
use SessionManager;
use SurveyUtil;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use UserManager;

/**
 * legacy-admin-05: survey_report.php and lp_tracking.php used platform-wide role checks with no relationship to
 * the SPECIFIC user_id/course being reported on.
 *
 * survey_report.php: the gate was api_is_platform_admin(true, true), which also passes for session admins and
 * HRM -- the requested user_id was then reported on with no follow/session relationship check at all. Fixed by
 * requiring, for a non-global-admin session admin/HRM, an actual relationship to user_id (a managed session the
 * user is subscribed to, or a direct HRM follow relation), before api_get_user_info($userId) is even called.
 *
 * lp_tracking.php: api_is_drh() (a platform-wide HRM flag) passed for ANY student_id, and api_is_course_tutor()
 * reflects the AMBIENT current-course-context tutor flag, not the course this request actually names (a
 * separate "course" GET parameter, independent of cid) -- so a tutor of course A could view learning-path
 * detail of course B just by changing "course". Fixed by replacing api_is_drh()/api_is_course_tutor()/
 * api_is_platform_admin(true) (session-admin bypass) with learnpath::mayViewStatsOfUser() (same pattern
 * lp_stats.php's own gate already uses), scoped against the SPECIFIC course/session this request names.
 *
 * Follow-up round (reviewer, after the first fix landed): three narrower gaps.
 *
 * 1. HIGH -- lp_tracking.php's export_stats case authorized the actor for $user_id/$courseId/$lp_id at the
 * page-level gate, but then loaded an arbitrary CLpItemView straight from the request's extend_attempt_id, with
 * no check that THIS SPECIFIC item-view record actually belongs to that authorized user/course/lp. An authorized
 * actor could still pull another student's (or another course's/learning path's) attempt data by supplying an
 * unrelated id. Fixed by learnpath::itemViewBelongsTo(), a new static helper (mirroring the existing
 * lpItemBelongsToLp()) that compares the loaded CLpItemView's own user/course/lp against the ones the gate
 * already authorized, called right after the item view is loaded and before any of its data is used.
 *
 * 2. The page-level gate itself was also strengthened in the same round: MySpace::isCourseManagedByUser() was
 * replaced with learnpath::mayViewStatsOfUser($actorId, $user_id, $courseId, $session_id), which -- unlike the
 * checks it replaces -- requires $user_id to actually be a learner of $courseId before any
 * teacher/coach/boss/HRM relationship can satisfy it, plus a session-admin branch mirroring lp_stats.php's own
 * gate (SessionManager::canManageSessionId() + learnpath::userIsLearnerOfCourse(), both scoped to the named
 * session).
 *
 * 3. MEDIUM -- survey_report.php's session-admin branch proved the actor manages SOME session the target user
 * is in, but then called SurveyManager::surveyReport($userInfo) unscoped, returning invitations across ALL the
 * user's sessions, not just the overlapping (authorized) ones. Fixed by computing the overlapping session ids
 * (restricted to the user's STUDENT subscriptions specifically, via
 * SessionManager::getCourseSubscriptionsOfUser($userId, Session::STUDENT) -- not any subscription type, since
 * the target user could also be a coach/teacher of a course in a session the admin manages, which must not count
 * as "a managed student" there) and passing them to a new optional 3rd parameter of surveyReport(), which skips
 * any invitation whose session is not in that list (and, since a base-course invitation has no session, skips
 * those too for a session admin, who has no course-level relation of their own).
 *
 * These tests exercise the exact functions the pages' gates compose, with real relationship data, plus
 * source-pinning assertions confirming the broad role checks were actually replaced (both pages render a full
 * HTML report, which is impractical to execute directly in a unit test).
 */
final class SurveyReportAndLpTrackingAccessTest extends AbstractApiTest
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
     * survey_report.php: a session admin with no overlap between their managed sessions and the target user's
     * own sessions must be denied -- this is exactly what the bare api_is_platform_admin(true, true) gate used
     * to allow.
     */
    public function testSurveyReportSessionAdminWithNoManagedSessionOverlapIsDenied(): void
    {
        $sessionAdmin = $this->createUser('ms05_sa_none', '', '', 'ROLE_SESSION_MANAGER');
        $managedSession = $this->createSession('ms05 survey managed session');
        $this->getEntityManager()->persist($managedSession);
        $this->getEntityManager()->flush();

        $targetUser = $this->createUser('ms05_survey_target_a');

        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        $targetSessionIds = array_column(SessionManager::getCourseSubscriptionsOfUser($targetUser->getId()), 'session_id');

        self::assertSame([], array_intersect($managedSessionIds, $targetSessionIds));
    }

    /**
     * Positive path: a session admin managing a session the target user is actually subscribed to must be
     * allowed.
     */
    public function testSurveyReportSessionAdminManagingTheUsersSessionIsAllowed(): void
    {
        $sessionAdmin = $this->createUser('ms05_sa_managing', '', '', 'ROLE_SESSION_MANAGER');
        $session = $this->createSession('ms05 survey session managed and shared');
        $session->addSessionAdmin($sessionAdmin);
        $course = $this->createCourse('ms05 survey course');
        $session->addCourse($course);

        $targetUser = $this->createUser('ms05_survey_target_b');
        $session->addUserInSession(SessionEntity::STUDENT, $targetUser);
        $session->addUserInCourse(SessionEntity::STUDENT, $targetUser, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        $targetSessionIds = array_column(SessionManager::getCourseSubscriptionsOfUser($targetUser->getId()), 'session_id');

        self::assertNotSame([], array_intersect($managedSessionIds, $targetSessionIds));
    }

    /**
     * survey_report.php: an HRM user not following the target user must be denied.
     */
    public function testSurveyReportHrmNotFollowingTheTargetIsDenied(): void
    {
        $hrm = $this->createUser('ms05_hrm_none', '', '', 'ROLE_HR');
        $targetUser = $this->createUser('ms05_survey_target_c');

        self::assertFalse(UserManager::is_user_followed_by_drh($targetUser->getId(), $hrm->getId()));
    }

    /**
     * Positive path: an HRM user following the target user must be allowed.
     */
    public function testSurveyReportHrmFollowingTheTargetIsAllowed(): void
    {
        $hrm = $this->createUser('ms05_hrm_following', '', '', 'ROLE_HR');
        $targetUser = $this->createUser('ms05_survey_target_d');

        $relation = (new UserRelUser())
            ->setUser($targetUser)
            ->setFriend($hrm)
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_RRHH)
        ;
        $this->getEntityManager()->persist($relation);
        $this->getEntityManager()->flush();

        self::assertTrue(UserManager::is_user_followed_by_drh($targetUser->getId(), $hrm->getId()));
    }

    /**
     * Pins, by source, that survey_report.php's gate no longer admits session admins/HRM unconditionally, and
     * that the per-user check runs before the user's info is loaded.
     */
    public function testSurveyReportSourcePinsThePerUserCheck(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/survey_report.php');
        self::assertNotSame('', $source, 'survey_report.php is missing');

        self::assertStringNotContainsString(
            'api_is_platform_admin(true, true)',
            $source,
            'the old gate admitted session admins/HRM unconditionally, with no relationship check at all'
        );
        self::assertStringContainsString(
            '$isAuthorizedForUser = $isGlobalAdmin',
            $source
        );
        self::assertStringContainsString(
            'UserManager::is_user_followed_by_drh($userId, $actorId)',
            $source
        );
        self::assertStringContainsString(
            'SessionManager::getSessionsForAdmin($actorId)',
            $source
        );

        $checkPos = strpos($source, 'if (!$isAuthorizedForUser) {');
        $userInfoPos = strpos($source, '$userInfo = api_get_user_info($userId);');
        self::assertIsInt($checkPos);
        self::assertIsInt($userInfoPos);
        self::assertGreaterThan(
            $checkPos,
            $userInfoPos,
            'the authorization check must run before the user info (and thus the survey report) is loaded'
        );
    }

    /**
     * lp_tracking.php: a session admin not managing the named session, and with no other relationship to the
     * student, must be denied -- matching the fix's intent (course tutor was ambient/mis-scoped and
     * api_is_drh()/api_is_platform_admin(true) had no course relationship check at all).
     */
    public function testLpTrackingSessionAdminWithNoManagedSessionIsDeniedForCourse(): void
    {
        $sessionAdmin = $this->createUser('ms05_lp_sa_none', '', '', 'ROLE_SESSION_MANAGER');
        $student = $this->createUser('ms05_lp_student_none');
        $session = $this->createSession('ms05 lp session unmanaged');
        $course = $this->createCourse('ms05 lp course unrelated');
        $session->addCourse($course);
        $session->addUserInSession(SessionEntity::STUDENT, $student);
        $session->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);

        self::assertFalse(
            learnpath::mayViewStatsOfUser($sessionAdmin->getId(), $student->getId(), $course->getId(), $session->getId())
        );
        self::assertFalse(
            SessionManager::canManageSessionId((int) $session->getId()),
            'sanity check: this admin must not manage this session'
        );
    }

    /**
     * Positive path: a session admin managing the named session, for a student who is actually a learner of the
     * course in it, must be allowed -- the same pattern lp_stats.php's own gate already uses.
     */
    public function testLpTrackingSessionAdminManagingTheCourseIsAllowed(): void
    {
        $sessionAdmin = $this->createUser('ms05_lp_sa_managing', '', '', 'ROLE_SESSION_MANAGER');
        $session = $this->createSession('ms05 lp session managed');
        $session->addSessionAdmin($sessionAdmin);
        $course = $this->createCourse('ms05 lp course managed');
        $session->addCourse($course);
        $student = $this->createUser('ms05_lp_student_managed');
        $session->addUserInSession(SessionEntity::STUDENT, $student);
        $session->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);

        self::assertTrue(SessionManager::canManageSessionId((int) $session->getId()));
        self::assertTrue(
            learnpath::userIsLearnerOfCourse($student->getId(), $course->getId(), (int) $session->getId())
        );
    }

    /**
     * Positive path, plain teacher: CourseManager::isCourseTeacher() (kept, already course-specific) must still
     * allow the course's own teacher.
     */
    public function testLpTrackingCourseTeacherIsAllowed(): void
    {
        $teacher = $this->createUser('ms05_lp_teacher', '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('ms05 lp course teacher');
        $course->addSubscriptionForUser($teacher, 0, '', CourseRelUser::TEACHER);
        $this->getEntityManager()->persist($course);
        $this->getEntityManager()->flush();

        self::assertTrue(CourseManager::isCourseTeacher($teacher->getId(), $course->getId()));
    }

    /**
     * Pins, by source, that lp_tracking.php's gate no longer uses the ambient/platform-wide role checks, and
     * resolves the course from the request's own "course" parameter rather than the ambient context.
     */
    public function testLpTrackingSourcePinsTheCourseSpecificCheck(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/lp_tracking.php');
        self::assertNotSame('', $source, 'lp_tracking.php is missing');

        self::assertStringNotContainsString(
            '!api_is_platform_admin(true) &&',
            $source,
            'api_is_platform_admin(true) admitted ANY session admin unconditionally'
        );
        self::assertStringNotContainsString(
            '!api_is_drh() &&',
            $source,
            'api_is_drh() is a platform-wide HRM flag with no relationship to the specific student_id'
        );
        self::assertStringNotContainsString(
            '!api_is_course_tutor() &&',
            $source,
            'api_is_course_tutor() reflects the AMBIENT course context, not the course this request names'
        );
        self::assertStringNotContainsString(
            'MySpace::isCourseManagedByUser',
            $source,
            'too broad for this gate -- replaced with learnpath::mayViewStatsOfUser(), which requires the '
            .'student to actually be a learner of the course before any relationship can satisfy it'
        );
        self::assertStringContainsString(
            'learnpath::mayViewStatsOfUser($actorId, $user_id, $courseId, $session_id)',
            $source
        );
        self::assertStringContainsString(
            'SessionManager::canManageSessionId($session_id)',
            $source,
            'the session-admin branch, mirroring lp_stats.php\'s own gate'
        );
    }

    /**
     * Round 2 (reviewer), finding 1 (HIGH): the item-view binding check. An authorized actor (already cleared
     * for $user_id/$courseId/$lp_id by the page-level gate) must still be denied a DIFFERENT student's, or a
     * different course's/learning path's, item-view record -- learnpath::itemViewBelongsTo() is what the
     * export_stats case now calls right after loading the item view, before any of its data is used.
     */
    public function testLpTrackingItemViewBindingDeniesAMismatchedStudentOrCourse(): void
    {
        $container = self::getContainer();
        $courseRepo = $container->get(CourseRepository::class);

        $teacher = $this->createUser('ms05_lp_item_teacher');
        $course = $this->createCourse('ms05 lp item course');
        $otherCourse = $this->createCourse('ms05 lp item other course');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $student = $this->createUser('ms05_lp_item_student');
        $otherStudent = $this->createUser('ms05_lp_item_other_student');

        $lp = (new CLp())
            ->setTitle('ms05 lp item lp')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(false)
            ->setMaxAttempts(0)
        ;
        $container->get(CLpRepository::class)->createLp($lp);

        // The item-view graph is intentionally built WITHOUT persisting it: itemViewBelongsTo() only reads
        // getUser()/getCourse()/getLp(), so an in-memory CLpView/CLpItemView wired to real, persisted
        // user/course/lp entities is enough to exercise the exact comparison the fix relies on. $teacher is
        // used as the actor throughout: it is the course teacher, so it is unconditionally authorized once the
        // identity (user/course/lp) actually matches -- these assertions are about the identity check, not
        // about which roles are authorized (covered by the dedicated session tests below).
        $view = (new CLpView())->setUser($student)->setCourse($course)->setLp($lp);
        $itemView = (new CLpItemView())->setView($view);

        $lpId = (int) $lp->getIid();

        self::assertTrue(
            learnpath::itemViewBelongsTo($itemView, $teacher->getId(), $student->getId(), $course->getId(), $lpId),
            'sanity check: the item view does belong to its own student/course/lp, and its teacher may view it'
        );
        self::assertFalse(
            learnpath::itemViewBelongsTo($itemView, $teacher->getId(), $otherStudent->getId(), $course->getId(), $lpId),
            'a DIFFERENT student\'s item view must not be accepted even for the authorized course/lp'
        );
        self::assertFalse(
            learnpath::itemViewBelongsTo($itemView, $teacher->getId(), $student->getId(), $otherCourse->getId(), $lpId),
            'the SAME student\'s item view in a DIFFERENT course must not be accepted'
        );
    }

    /**
     * Round 4 (reviewer), fail-open bug in round 3's own fix: itemViewBelongsTo() treated a caller-supplied
     * $sessionId <= 0 as "unrestricted", trusting the REQUEST's claimed/ambient session instead of the item
     * view's own real one. But the page-level gate can legitimately pass with session_id = 0 for an actor who
     * merely coaches SOME session of the student (mayViewStatsOfUser()'s own "0 = any session" convention) --
     * that does not mean every session's attempt data is authorized. Fixed by dropping the caller-supplied
     * session entirely: itemViewBelongsTo() now takes $actorId and derives the item view's REAL session itself,
     * re-authorizing against that one. A coach of session A must still be denied a DIFFERENT session B's item
     * view of the very same user/course/lp, even though the SAME coach is legitimately allowed session A's.
     */
    public function testLpTrackingItemViewBindingDeniesACoachOfADifferentSessionThanTheRealOne(): void
    {
        $container = self::getContainer();
        $courseRepo = $container->get(CourseRepository::class);

        $creator = $this->createUser('ms05_lp_item_coach_creator');
        $course = $this->createCourse('ms05 lp item coach course');
        $courseRepo->update($course);

        $coach = $this->createUser('ms05_lp_item_coach');
        $student = $this->createUser('ms05_lp_item_coach_student');

        $sessionA = $this->createSession('ms05 lp item coach session A');
        $sessionA->addCourse($course);
        $sessionA->addUserInCourse(SessionEntity::COURSE_COACH, $coach, $course);
        $sessionA->addUserInSession(SessionEntity::STUDENT, $student);
        $sessionA->addUserInCourse(SessionEntity::STUDENT, $student, $course);

        $sessionB = $this->createSession('ms05 lp item coach session B');
        $sessionB->addCourse($course);
        $sessionB->addUserInSession(SessionEntity::STUDENT, $student);
        $sessionB->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        // $coach has NO relationship at all to session B.

        $this->getEntityManager()->persist($sessionA);
        $this->getEntityManager()->persist($sessionB);
        $this->getEntityManager()->flush();

        $lp = (new CLp())
            ->setTitle('ms05 lp item coach lp')
            ->setParent($course)
            ->setCreator($creator)
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(false)
            ->setMaxAttempts(0)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $lpId = (int) $lp->getIid();

        $viewInSessionA = (new CLpView())->setUser($student)->setCourse($course)->setLp($lp)->setSession($sessionA);
        $itemViewInSessionA = (new CLpItemView())->setView($viewInSessionA);

        $viewInSessionB = (new CLpView())->setUser($student)->setCourse($course)->setLp($lp)->setSession($sessionB);
        $itemViewInSessionB = (new CLpItemView())->setView($viewInSessionB);

        self::assertTrue(
            learnpath::itemViewBelongsTo($itemViewInSessionA, $coach->getId(), $student->getId(), $course->getId(), $lpId),
            'the coach does manage session A, so its own item view must be allowed'
        );
        self::assertFalse(
            learnpath::itemViewBelongsTo($itemViewInSessionB, $coach->getId(), $student->getId(), $course->getId(), $lpId),
            'the coach does NOT manage session B -- its item view must be denied even though the same coach '
            .'legitimately manages session A of the very same student/course/lp (this is what "sending '
            .'id_session=0" used to bypass before this fix)'
        );
    }

    /**
     * Round 4 (reviewer): a non-session (base-course) item view must never be reachable through a
     * session-scoped relationship alone -- a session coach has no business viewing base-course data just
     * because they coach some session of the same student/course.
     */
    public function testLpTrackingItemViewBindingDeniesACoachForANonSessionItemView(): void
    {
        $container = self::getContainer();
        $courseRepo = $container->get(CourseRepository::class);

        $creator = $this->createUser('ms05_lp_item_coach_base_creator');
        $course = $this->createCourse('ms05 lp item coach base course');
        $courseRepo->update($course);

        $coach = $this->createUser('ms05_lp_item_coach_base');
        $student = $this->createUser('ms05_lp_item_coach_base_student');

        $session = $this->createSession('ms05 lp item coach base session');
        $session->addCourse($course);
        $session->addUserInCourse(SessionEntity::COURSE_COACH, $coach, $course);
        $session->addUserInSession(SessionEntity::STUDENT, $student);
        $session->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $lp = (new CLp())
            ->setTitle('ms05 lp item coach base lp')
            ->setParent($course)
            ->setCreator($creator)
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(false)
            ->setMaxAttempts(0)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $lpId = (int) $lp->getIid();

        // No ->setSession(): a base-course item view.
        $view = (new CLpView())->setUser($student)->setCourse($course)->setLp($lp);
        $itemView = (new CLpItemView())->setView($view);

        self::assertFalse(
            learnpath::itemViewBelongsTo($itemView, $coach->getId(), $student->getId(), $course->getId(), $lpId),
            'coaching a session must not grant access to a non-session (base-course) item view'
        );
    }

    /**
     * Round 2 (reviewer), finding 3 (MEDIUM): a session admin's survey report must be scoped to the overlapping
     * (authorized) sessions only, restricted to the target's STUDENT subscriptions -- the target could also be
     * a coach/teacher of a course in a session the admin manages, which must not count as "a managed student".
     */
    public function testSurveyReportSessionAdminStudentSubscriptionsExcludeACoachRelation(): void
    {
        $sessionAdmin = $this->createUser('ms05_sa_coach_mismatch', '', '', 'ROLE_SESSION_MANAGER');
        $session = $this->createSession('ms05 survey session coach mismatch');
        $session->addSessionAdmin($sessionAdmin);
        $course = $this->createCourse('ms05 survey course coach mismatch');
        $session->addCourse($course);

        // The target is a COURSE COACH of this session's course, never a student of it.
        $targetUser = $this->createUser('ms05_survey_target_coach');
        $session->addUserInCourse(SessionEntity::COURSE_COACH, $targetUser, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $studentSubscriptions = SessionManager::getCourseSubscriptionsOfUser($targetUser->getId(), SessionEntity::STUDENT);
        $anySubscriptions = SessionManager::getCourseSubscriptionsOfUser($targetUser->getId());

        self::assertSame(
            [],
            $studentSubscriptions,
            'a course-coach relation must not be reported when restricted to STUDENT subscriptions'
        );
        self::assertNotSame(
            [],
            $anySubscriptions,
            'sanity check: the unrestricted lookup (used elsewhere, e.g. myStudents.php) does see this relation'
        );
    }

    /**
     * Pins, by source, that survey_report.php restricts the overlap computation to STUDENT subscriptions and
     * passes it through to SurveyManager::surveyReport(), instead of calling it unscoped.
     */
    public function testSurveyReportSourcePinsTheSessionScopedReport(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/survey_report.php');
        self::assertNotSame('', $source, 'survey_report.php is missing');

        self::assertStringContainsString(
            'SessionManager::getCourseSubscriptionsOfUser($userId, Session::STUDENT)',
            $source,
            'the overlap computation must be restricted to STUDENT subscriptions specifically'
        );
        self::assertStringContainsString(
            'SurveyManager::surveyReport($userInfo, 0, $sessionAdminAllowedSessionIds)',
            $source
        );
        self::assertStringContainsString(
            'SurveyManager::surveyReport($userInfo, 1, $sessionAdminAllowedSessionIds)',
            $source,
            'both calls must pass the session-admin scoping through, not just the first one'
        );
    }

    /**
     * Round 3 (reviewer), finding 2 (MEDIUM): surveyReport()'s $allowedSessionIds only decided which INVITATION
     * row to list -- the per-user answer table itself, built by SurveyUtil::displayCompleteReport(), still
     * queried every answer the user ever gave to that survey, with no session filter at all. The same base
     * survey answered by the same user in both a managed and an unmanaged session would render both sessions'
     * answers in the "managed" report. Fixed by a new optional $sessionId parameter on displayCompleteReport(),
     * applied as a condition on the answer query; surveyReport() now passes the invitation's own session id
     * through whenever it is scoping the surrounding report by $allowedSessionIds.
     */
    public function testSurveyCompleteReportSessionScopingExcludesAnUnmanagedSessionsAnswer(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $student = $this->createUser('ms05_survey_session_scope_student');

        $managedSessionId = 900001;
        $otherSessionId = 900002;

        $conn->insert('c_survey', [
            'code' => 'ms05_survey_session_scope',
            'title' => 'ms05 survey session scope',
            'lang' => 'english',
            'avail_from' => '2026-01-01 00:00:00',
            'avail_till' => '2026-12-31 00:00:00',
            'is_shared' => '0',
            'template' => 'template',
            'creation_date' => '2026-01-01 00:00:00',
            'invited' => 0,
            'answered' => 0,
            'invite_mail' => '',
            'reminder_mail' => '',
            'mail_subject' => '',
            'anonymous' => '0',
            'shuffle' => 0,
            'one_question_per_page' => 0,
            'survey_version' => '',
            'survey_type' => 0,
            'show_form_profile' => 0,
            'form_fields' => '',
        ]);
        $surveyId = (int) $conn->lastInsertId();

        $conn->insert('c_survey_question', [
            'survey_id' => $surveyId,
            'survey_question' => 'ms05 open question',
            'survey_question_comment' => '',
            'type' => 'open',
            'display' => 'vertical',
            'sort' => 1,
            'shared_question_id' => 0,
            'max_value' => 0,
            'survey_group_pri' => 0,
            'survey_group_sec1' => 0,
            'survey_group_sec2' => 0,
            'is_required' => 0,
        ]);
        $questionId = (int) $conn->lastInsertId();

        // Same user, same survey/question, answered once in each session -- the free-text answer (stored in
        // option_id for an "open" question) is what display_complete_report_row() prints verbatim, so it
        // doubles here as a marker distinguishing the two sessions' rows.
        $conn->insert('c_survey_answer', [
            'survey_id' => $surveyId,
            'question_id' => $questionId,
            'option_id' => 'ms05-managed-session-answer',
            'value' => 0,
            'user' => (string) $student->getId(),
            'session_id' => $managedSessionId,
            'c_lp_item_id' => 0,
        ]);
        $conn->insert('c_survey_answer', [
            'survey_id' => $surveyId,
            'question_id' => $questionId,
            'option_id' => 'ms05-other-session-answer',
            'value' => 0,
            'user' => (string) $student->getId(),
            'session_id' => $otherSessionId,
            'c_lp_item_id' => 0,
        ]);

        $this->getEntityManager()->clear();

        /** @var CSurvey $survey */
        $survey = $this->getEntityManager()->find(CSurvey::class, $surveyId);

        // The report reads the course of the request.
        $_REQUEST['cid'] = (int) $conn->fetchOne('SELECT MIN(id) FROM course');
        if (0 === $_REQUEST['cid']) {
            $_REQUEST['cid'] = (int) $this->createCourse('ms05 report course')->getId();
        }

        $scopedToManaged = SurveyUtil::displayCompleteReport($survey, 0, false, false, false, 0, $managedSessionId);
        self::assertStringContainsString(
            'ms05-managed-session-answer',
            $scopedToManaged,
            'the managed session\'s own answer must still be shown'
        );
        self::assertStringNotContainsString(
            'ms05-other-session-answer',
            $scopedToManaged,
            'an unmanaged session\'s answer must not leak into a session-scoped report'
        );

        $scopedToOther = SurveyUtil::displayCompleteReport($survey, 0, false, false, false, 0, $otherSessionId);
        self::assertStringContainsString('ms05-other-session-answer', $scopedToOther);
        self::assertStringNotContainsString(
            'ms05-managed-session-answer',
            $scopedToOther,
            'the filter must work the other way round too, not just happen to suppress one fixed side'
        );

        unset($_REQUEST['cid']);
    }
}
