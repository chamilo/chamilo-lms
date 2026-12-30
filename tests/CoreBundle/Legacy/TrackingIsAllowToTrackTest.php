<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tracking;

/**
 * legacy-admin-02: Tracking::isAllowToTrack() used to return true for ANY teacher with the platform-wide
 * "can create courses" permission (api_is_allowed_to_create_course()), unrelated to whether they actually teach
 * the specific course/session being viewed. A teacher could view tracking/report data of any course or session
 * by passing an arbitrary session_id in the URL.
 *
 * The fix removes that branch and, while at it, scopes the session-admin bypass (previously unconditional via
 * api_is_platform_admin(true, true)) to the allow_session_admins_to_manage_all_sessions setting, consistent with
 * SessionManager::getSessionsForAdmin()'s own admin-session-list scoping. The platform-admin, followed-session HRM, general-coach,
 * course-tutor and course-admin paths are preserved so legitimate roles are not locked out.
 */
final class TrackingIsAllowToTrackTest extends AbstractApiTest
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
        ChamiloSession::erase('is_courseTutor');
        ChamiloSession::erase('is_session_general_coach');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        ChamiloSession::erase('is_courseTutor');
        ChamiloSession::erase('is_session_general_coach');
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

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
        $this->getEntityManager()->clear();
    }

    public function testPlatformAdminIsAlwaysAllowed(): void
    {
        $session = $this->createSession('t02_admin_sess');
        $this->loginAs($this->getUser('admin'));

        self::assertTrue(Tracking::isAllowToTrack($session->getId()));
    }

    public function testHrmIsAllowedOnlyInASessionSheFollows(): void
    {
        $session = $this->createSession('t02_hrm_sess');
        $unrelated = $this->createSession('t02_hrm_unrelated_sess');
        $hrm = $this->createUser('t02_hrm', '', '', 'ROLE_HR');
        $session->addUserInSession(Session::DRH, $hrm);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $this->loginAs($hrm);

        self::assertTrue(Tracking::isAllowToTrack($session->getId()));
        self::assertFalse(Tracking::isAllowToTrack($unrelated->getId()));
    }

    public function testGeneralCoachOfTheSessionIsAllowed(): void
    {
        $session = $this->createSession('t02_coach_sess');
        $coach = $this->createUser('t02_coach', '', '', 'ROLE_TEACHER');
        $session->addGeneralCoach($coach);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $this->loginAs($coach);

        self::assertTrue(Tracking::isAllowToTrack($session->getId()));
    }

    /**
     * The actual finding: a teacher who may create courses platform-wide (and so used to pass through
     * api_is_allowed_to_create_course()) but has no relationship at all to this specific session must now be
     * denied, instead of being able to track it by only changing the session_id in the URL.
     */
    public function testTeacherAllowedToCreateCoursesButUnrelatedToTheSessionIsDenied(): void
    {
        $this->setSetting('workflows.allow_users_to_create_courses', 'true');
        $session = $this->createSession('t02_unrelated_sess'); // general coach: the "admin" fixture user only
        $outsiderTeacher = $this->createUser('t02_outsider', '', '', 'ROLE_TEACHER');
        $this->loginAs($outsiderTeacher);

        self::assertFalse(Tracking::isAllowToTrack($session->getId()));
    }

    /**
     * Positive path: a teacher actually subscribed/teaching the ambient course (the contextual
     * ROLE_CURRENT_COURSE_TEACHER role api_is_course_admin() reads) must still be allowed, with no session at all.
     */
    public function testCourseTeacherOfTheAmbientCourseIsAllowed(): void
    {
        $teacher = $this->createUser('t02_course_teacher', '', '', 'ROLE_TEACHER');
        $teacher->addRole('ROLE_CURRENT_COURSE_TEACHER');
        $this->loginAs($teacher);

        self::assertTrue(Tracking::isAllowToTrack(0));
    }

    /**
     * allow_session_admins_to_manage_all_sessions defaults to 'false' (SessionSettingsSchema), so a session
     * admin who does not manage this session is denied out of the box, with no setting changed at all.
     */
    public function testSessionAdminIsDeniedAnUnmanagedSessionByDefault(): void
    {
        $session = $this->createSession('t02_sa_default_sess');
        $sessionAdmin = $this->createUser('t02_sa_default', '', '', 'ROLE_SESSION_MANAGER');
        $this->loginAs($sessionAdmin);

        self::assertFalse(Tracking::isAllowToTrack($session->getId()));
    }

    public function testSessionAdminIsAllowedAnyUnmanagedSessionWhenSettingAllowsManagingAll(): void
    {
        $this->setSetting('allow_session_admins_to_manage_all_sessions', 'true');
        $session = $this->createSession('t02_sa_wide_sess');
        $sessionAdmin = $this->createUser('t02_sa_wide', '', '', 'ROLE_SESSION_MANAGER');
        $this->loginAs($sessionAdmin);

        self::assertTrue(Tracking::isAllowToTrack($session->getId()));
    }

    public function testSessionAdminIsDeniedAnUnmanagedSessionWhenRestricted(): void
    {
        $this->setSetting('allow_session_admins_to_manage_all_sessions', 'false');
        $session = $this->createSession('t02_sa_restricted_sess');
        $sessionAdmin = $this->createUser('t02_sa_restricted', '', '', 'ROLE_SESSION_MANAGER');
        $this->loginAs($sessionAdmin);

        self::assertFalse(Tracking::isAllowToTrack($session->getId()));
    }

    public function testSessionAdminIsAllowedAManagedSessionWhenRestricted(): void
    {
        $this->setSetting('allow_session_admins_to_manage_all_sessions', 'false');
        $session = $this->createSession('t02_sa_managed_sess');
        $sessionAdmin = $this->createUser('t02_sa_managed', '', '', 'ROLE_SESSION_MANAGER');
        $session->addSessionAdmin($sessionAdmin);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $this->loginAs($sessionAdmin);

        self::assertTrue(Tracking::isAllowToTrack($session->getId()));
    }
}
