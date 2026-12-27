<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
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
 * api_is_platform_admin(true) (session-admin bypass) with MySpace::isCourseManagedByUser($courseEntity, ...),
 * which resolves teacher/tutor/coach/HRM/session-admin against the SPECIFIC course this request names.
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
        parent::tearDown();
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

        self::assertFalse(UserManager::is_user_followed_by_hrm($targetUser->getId(), $hrm->getId()));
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

        self::assertTrue(UserManager::is_user_followed_by_hrm($targetUser->getId(), $hrm->getId()));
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
            'UserManager::is_user_followed_by_hrm($userId, $actorId)',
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
     * lp_tracking.php: MySpace::isCourseManagedByUser() -- what the fixed gate now calls -- correctly denies a
     * session admin for a course outside any session they manage, matching the fix's intent (course tutor was
     * ambient/mis-scoped and api_is_drh()/api_is_platform_admin(true) had no course relationship check at all).
     */
    public function testLpTrackingSessionAdminWithNoManagedSessionIsDeniedForCourse(): void
    {
        $sessionAdmin = $this->createUser('ms05_lp_sa_none', '', '', 'ROLE_SESSION_MANAGER');
        $unrelatedCourse = $this->createCourse('ms05 lp course unrelated');

        self::assertFalse(MySpace::isCourseManagedByUser($unrelatedCourse, $sessionAdmin));
    }

    /**
     * Positive path: a session admin managing a session containing the course must be allowed.
     */
    public function testLpTrackingSessionAdminManagingTheCourseIsAllowed(): void
    {
        $sessionAdmin = $this->createUser('ms05_lp_sa_managing', '', '', 'ROLE_SESSION_MANAGER');
        $session = $this->createSession('ms05 lp session managed');
        $session->addSessionAdmin($sessionAdmin);
        $course = $this->createCourse('ms05 lp course managed');
        $session->addCourse($course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        self::assertTrue(MySpace::isCourseManagedByUser($course, $sessionAdmin));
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
        self::assertStringContainsString(
            '$courseEntity = api_get_course_entity($courseId);',
            $source
        );
        self::assertStringContainsString(
            'MySpace::isCourseManagedByUser($courseEntity, $actorUser)',
            $source,
            'the course-specific replacement for the three role-wide checks removed above'
        );
    }
}
