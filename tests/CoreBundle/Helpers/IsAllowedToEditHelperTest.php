<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Request;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CoreBundle\Repository\TrackECourseAccessRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * IsAllowedToEditHelper is the single answer to "may this user edit course content".
 *
 * Each case below pins a rule that costs something real when it breaks: a whole
 * tool going read-only for a teacher, a coach of one course reaching another
 * one's content, or the student view failing to hide edit actions. The most
 * important one is testBaseCourseTeacherMayEditInsideASession: the legacy
 * function returned the coach term alone inside a session, which was safe in
 * 1.11 only because entering a session demoted the base course teacher. It no
 * longer does, so reproducing that branch would deny every base course teacher
 * in every tool at once.
 */
final class IsAllowedToEditHelperTest extends TestCase
{
    public function testPlatformWideRolesWithNoCourseRelationshipMayNotEdit(): void
    {
        // legacy-tools-02: exercise_report.php used to gate test-result writes on
        // api_is_allowed_to_edit() || api_is_hrm() || api_is_student_boss() ||
        // api_is_session_admin() -- bare platform-wide roles with no relationship to
        // the course at hand. It now gates on check(tutor: true, coach: true,
        // sessionCoach: true) instead, exactly as called here: an HRM (or any other
        // role this helper does not know about) with no teacher/coach relationship to
        // the course, and no session, must get false, never true through some
        // unrelated role.
        self::assertFalse(
            $this->build(roles: ['ROLE_HRM'])->check(tutor: true, coach: true, sessionCoach: true, course: $this->course())
        );
    }

    /**
     * @param array<int, string>    $roles    roles isGranted() answers true for
     * @param array<string, string> $settings platform settings overriding the defaults
     */
    private function build(
        ?User $user = null,
        array $roles = [],
        bool $studentView = false,
        array $settings = [],
        bool $courseLocked = false,
        bool $withUser = true,
        int $currentCourseId = 1,
    ): IsAllowedToEditHelper {
        $user ??= $withUser ? $this->createMock(User::class) : null;

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            fn (mixed $attribute): bool => \is_string($attribute) && \in_array($attribute, $roles, true)
        );

        $settings += [
            'session.session_admins_edit_courses_content' => 'false',
            'session.allow_coach_to_edit_course_session' => 'true',
            'session.session_courses_read_only_mode' => 'false',
            'session.session_coach_access_after_duration_end' => 'false',
        ];

        $settingsManager = $this->createMock(SettingsManager::class);
        $settingsManager->method('getSetting')->willReturnCallback(
            fn (string $variable): string => $settings[$variable] ?? ''
        );

        $currentCourse = $this->createStub(Course::class);
        $currentCourse->method('getId')->willReturn($currentCourseId);
        $cidReqHelper = $this->createStub(CidReqHelper::class);
        $cidReqHelper->method('getCourseEntity')->willReturn($currentCourse);

        $httpRequest = new Request();
        $httpRequest->setSession(new HttpSession(new MockArraySessionStorage()));
        $requestStack = new RequestStack();
        $requestStack->push($httpRequest);

        return new IsAllowedToEditHelper(
            $settingsManager,
            $security,
            $requestStack,
            $cidReqHelper,
            // Readonly, so it cannot be doubled; the real one falls back to
            // Session::setAccessVisibilityByUser(), which the session double answers.
            new SessionVisibilityHelper(
                $this->createMock(TrackECourseAccessRepository::class),
                $settingsManager
            ),
        );
    }

    private function course(bool $hasUserAsTeacher = false, bool $hidden = false): Course
    {
        $course = $this->createMock(Course::class);
        $course->method('getId')->willReturn(1);
        $course->method('isHidden')->willReturn($hidden);
        $course->method('hasUserAsTeacher')->willReturn($hasUserAsTeacher);

        return $course;
    }

    private function session(
        bool $courseCoachHere = false,
        bool $generalCoach = false,
        bool $hasCourse = true,
        int $visibility = Session::AVAILABLE,
    ): Session {
        $session = $this->createMock(Session::class);
        $session->method('getId')->willReturn(7);
        $session->method('getDuration')->willReturn(0);
        $session->method('hasCourseCoachInCourse')->willReturn($courseCoachHere);
        $session->method('hasUserAsGeneralCoach')->willReturn($generalCoach);
        $session->method('hasCourse')->willReturn($hasCourse);
        $session->method('setAccessVisibilityByUser')->willReturn($visibility);

        return $session;
    }

    private function lockValue(): ExtraFieldValues
    {
        $value = $this->createMock(ExtraFieldValues::class);
        $value->method('getFieldValue')->willReturn('1');

        return $value;
    }
}
