<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container as LegacyContainer;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseMembershipHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use PHPUnit\Framework\Attributes\DataProvider;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The lookups used in src must give the same answers as the legacy functions public/main still calls.
 */
final class CourseSessionLookupsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Course $course;
    private Session $session;
    private User $teacher;
    private User $student;
    private User $sessionStudent;
    private User $courseCoach;
    private User $generalCoach;
    private User $hrm;

    protected function setUp(): void
    {
        self::bootKernel();
        LegacyContainer::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        $this->course = $this->createCourse('Lookups');
        $this->session = $this->createSession('Lookups session');
        foreach (['teacher', 'student', 'sessionStudent', 'courseCoach', 'generalCoach', 'hrm'] as $name) {
            $this->{$name} = $this->createUser('lookups_'.strtolower($name));
        }

        $this->course->addUserAsTeacher($this->teacher);
        $this->course->addUserAsStudent($this->student);
        $this->session->addCourse($this->course);
        $this->session->addUserInSession(Session::STUDENT, $this->sessionStudent);
        $this->session->addUserInSession(Session::GENERAL_COACH, $this->generalCoach);
        $this->session->addUserInSession(Session::HRM, $this->hrm);
        $this->session->addUserInCourse(Session::STUDENT, $this->sessionStudent, $this->course);
        $this->session->addUserInCourse(Session::COURSE_COACH, $this->courseCoach, $this->course);
        $em = $this->getEntityManager();
        $em->persist($this->course);
        $em->persist($this->session);
        $em->flush();
    }

    public function testCourseMembership(): void
    {
        $helper = self::getContainer()->get(CourseMembershipHelper::class);
        $sessionId = (int) $this->session->getId();
        // user => [in the course, in the course through the session]
        $expected = [
            [$this->teacher, true, true],
            [$this->student, true, true],
            [$this->sessionStudent, false, true],
            [$this->courseCoach, false, true],
            [$this->generalCoach, false, true],
            [$this->hrm, false, false],
        ];

        foreach ($expected as [$user, $inCourse, $inSession]) {
            $userId = (int) $user->getId();
            self::assertSame($inCourse, $helper->isSubscribed($userId, $this->course), $user->getUsername());
            self::assertSame($inSession, $helper->isSubscribed($userId, $this->course, $sessionId), $user->getUsername());
            self::assertSame($inCourse, $helper->isSubscribedToAnyCourse($userId), $user->getUsername());

            self::assertSame($inCourse, CourseManager::is_user_subscribed_in_course($userId, $this->course->getCode()));
            self::assertSame($inSession, CourseManager::is_user_subscribed_in_course($userId, $this->course->getCode(), true, $sessionId));
            self::assertSame($inCourse, CourseManager::is_user_subscribed_in_course($userId));
        }
    }

    public function testCourseMembershipWhenOnlyTheSessionsCount(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_subscription_in_user_s_session', 'true');
        $helper = self::getContainer()->get(CourseMembershipHelper::class);
        $this->getEntityManager()->refresh($this->sessionStudent);

        foreach ([[$this->student, false], [$this->sessionStudent, true]] as [$user, $expected]) {
            $userId = (int) $user->getId();
            self::assertSame($expected, $helper->isSubscribed($userId, $this->course), $user->getUsername());
            self::assertSame($expected, CourseManager::is_user_subscribed_in_course($userId, $this->course->getCode()));
            self::assertFalse($helper->isSubscribedToAnyCourse($userId));
            self::assertFalse(CourseManager::is_user_subscribed_in_course($userId));
        }
    }

    public function testUserLimit(): void
    {
        $helper = self::getContainer()->get(CourseUserLimitHelper::class);
        $settings = self::getContainer()->get(SettingsManager::class);
        $courseId = (int) $this->course->getId();
        $newId = (int) $this->hrm->getId();
        $inside = [(int) $this->student->getId(), (int) $this->sessionStudent->getId()];

        self::assertSame(2, $helper->countStudents($courseId), 'One in the course and one in its session.');

        $settings->updateSetting('platform.hosting_limit_users_per_course', '0');
        self::assertFalse($helper->wouldExceed($courseId, [$newId]), 'Zero means no limit.');

        $settings->updateSetting('platform.hosting_limit_users_per_course', '3');
        self::assertSame(3, $helper->getLimit($courseId));
        self::assertFalse($helper->wouldExceed($courseId, [$newId, $newId, 0, ...$inside]));
        self::assertTrue($helper->wouldExceed($courseId, [$newId, (int) $this->generalCoach->getId()]));

        $settings->updateSetting('platform.hosting_limit_users_per_course', '2');
        self::assertFalse($helper->wouldExceed($courseId, $inside), 'Those already in the course take no new place.');
        self::assertTrue($helper->wouldExceed($courseId, [$newId]));
        self::assertStringContainsString('2', $helper->getExceededMessage($courseId));
    }

    public function testSessionLookups(): void
    {
        $sessions = self::getContainer()->get(SessionRepository::class);
        $subscriptions = self::getContainer()->get(SessionRelCourseRelUserRepository::class);
        $urlId = self::getContainer()->get(AccessUrlHelper::class)->getCurrentId();
        $sessionId = (int) $this->session->getId();
        $courseId = (int) $this->course->getId();
        $studentId = (int) $this->sessionStudent->getId();
        $coachId = (int) $this->courseCoach->getId();

        self::assertTrue($sessions->isStudentInSession($sessionId, $studentId));
        self::assertFalse($sessions->isStudentInSession($sessionId, (int) $this->generalCoach->getId()));
        self::assertSame([$studentId], $sessions->getStudentIds($sessionId));
        self::assertSame([$sessionId], $sessions->getIdsByCourseInUrl($courseId, $urlId));
        self::assertSame([], $sessions->getIdsByCourseInUrl($courseId, $urlId + 1000));
        self::assertSame([$sessionId], $sessions->getIdsAssignedToHrm((int) $this->hrm->getId(), $urlId));
        self::assertEquals(SessionManager::getSessionTitlesForSelect($urlId), $sessions->getTitlesByUrl($urlId));

        self::assertSame([$studentId], $subscriptions->getUserIds($sessionId, $courseId, Session::STUDENT));
        self::assertSame([$coachId], $subscriptions->getUserIds($sessionId, $courseId, Session::COURSE_COACH));
        self::assertSame([$coachId], $subscriptions->getUserIds($sessionId, null, Session::COURSE_COACH));
        self::assertSame([Session::STUDENT], $subscriptions->getUserStatuses($sessionId, $courseId, $studentId));
        self::assertSame([], $subscriptions->getUserStatuses($sessionId, $courseId, (int) $this->hrm->getId()));

        self::assertSame(
            [(int) $this->teacher->getId()],
            self::getContainer()->get(CourseRelUserRepository::class)->getTeacherIds($courseId)
        );
        self::assertInstanceOf(CourseRelUserRepository::class, $this->getEntityManager()->getRepository(CourseRelUser::class));
    }

    /**
     * @param array<string> $roles
     */
    #[DataProvider('managers')]
    public function testWhoManagesASession(array $roles, ?int $relation, bool $teachersAllowed, bool $allSessionsAllowed, bool $canManageSome, bool $canManageThis): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('session.allow_teachers_to_create_sessions', $teachersAllowed ? 'true' : 'false');
        $settings->updateSetting('session.allow_session_admins_to_manage_all_sessions', $allSessionsAllowed ? 'true' : 'false');
        $user = $this->createUser('lookups_manager');
        $user->setRoles($roles);
        if (null !== $relation) {
            $this->session->addUserInSession($relation, $user);
        }
        $this->getEntityManager()->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $helper = self::getContainer()->get(SessionAccessHelper::class);
        self::assertSame($canManageSome, $helper->canManageSessions());
        self::assertSame($canManageThis, $helper->canManage($this->session));
        self::assertSame($canManageThis, $helper->canManageId((int) $this->session->getId()));
        self::assertFalse($helper->canManageId(0));
        self::assertFalse($helper->canManageId(999999999));
    }

    public static function managers(): iterable
    {
        yield 'administrator' => [['ROLE_ADMIN'], null, false, false, true, true];

        yield 'session administrator of another session' => [['ROLE_SESSION_MANAGER'], null, false, false, true, false];

        yield 'session administrator of this session' => [['ROLE_SESSION_MANAGER'], Session::SESSION_ADMIN, false, false, true, true];

        yield 'session administrator allowed in every session' => [['ROLE_SESSION_MANAGER'], null, false, true, true, true];

        yield 'teacher' => [['ROLE_TEACHER'], Session::GENERAL_COACH, false, false, false, false];

        yield 'teacher allowed, not the general tutor' => [['ROLE_TEACHER'], null, true, false, true, false];

        yield 'teacher allowed, general tutor' => [['ROLE_TEACHER'], Session::GENERAL_COACH, true, false, true, true];

        yield 'student' => [['ROLE_STUDENT'], null, true, true, false, false];
    }
}
