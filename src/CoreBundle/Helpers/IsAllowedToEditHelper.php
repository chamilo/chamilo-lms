<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use ExtraFieldValue;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

readonly class IsAllowedToEditHelper
{
    public function __construct(
        private SettingsManager $settingsManager,
        private Security $security,
        private RequestStack $requestStack,
        private CidReqHelper $cidReqHelper,
        private SessionVisibilityHelper $sessionVisibilityHelper,
    ) {}

    public function check(
        bool $tutor = false,
        bool $coach = false,
        bool $sessionCoach = false,
        bool $checkStudentView = true,
        ?Course $course = null,
        ?Session $session = null,
    ): bool {
        /** @var User $user */
        $user = $this->security->getUser();

        $studentViewIsActive = 'studentview' === $this->requestStack->getSession()->get('studentview');

        $isSessionAdminAllowedToEdit = 'true' === $this->settingsManager->getSetting('session.session_admins_edit_courses_content', true);

        if ($user->isAdmin() || ($user->isSessionAdmin() && $isSessionAdminAllowedToEdit)) {
            if ($checkStudentView && $studentViewIsActive) {
                return false;
            }

            return true;
        }

        $currentCourse = $this->cidReqHelper->getCourseEntity();
        $course = $course ?: $currentCourse;

        // The contextual roles and the session of the request speak only about the course of the
        // request, never about another course that the caller passes.
        $isCurrentCourse = $course?->getId() === $currentCourse?->getId();
        $currentSession = $this->cidReqHelper->getSessionEntity();
        if ($isCurrentCourse) {
            $session = $session ?: $currentSession;
        }
        $isCurrentContext = $isCurrentCourse && $session?->getId() === $currentSession?->getId();

        if ($session && $course && 'true' === $this->settingsManager->getSetting('session.session_courses_read_only_mode', true)) {
            $lockExrafieldField = (new ExtraFieldValue('course'))
                ->get_values_by_handler_and_field_variable(
                    $course->getId(),
                    'session_courses_read_only_mode'
                )
            ;

            if (!empty($lockExrafieldField['value'])) {
                return false;
            }
        }

        // Restricted to the course on purpose: Session::hasCoach() also matches a coach of any
        // other course of the session.
        $isCoach = $session && $course && (
            ($session->hasUserAsGeneralCoach($user) && $session->hasCourse($course))
            || $session->hasCourseCoachInCourse($user, $course)
        );
        $isCoachAllowedToEdit = $isCoach && !$studentViewIsActive;

        $sessionVisibility = $session
            ? $this->sessionVisibilityHelper->getSessionVisibility($session, $user)
            : null;

        // ROLE_CURRENT_COURSE_SESSION_TEACHER is deliberately absent: every coach holds it, whatever the session's
        // read-only state or the coach setting, so only the coach terms below may speak for them.
        $isCourseAdmin = ($isCurrentContext && $user->hasRole('ROLE_CURRENT_COURSE_TEACHER'))
            || ($course && !$course->isHidden() && $course->hasUserAsTeacher($user));

        if (!$isCourseAdmin && $tutor) {
            $isCourseAdmin = $user->isCourseTutor($course, $session);
        }

        if (!$isCourseAdmin && $coach) {
            if (Session::READ_ONLY === $sessionVisibility) {
                $isCoachAllowedToEdit = false;
            }

            if ('true' === $this->settingsManager->getSetting('session.allow_coach_to_edit_course_session', true)) {
                $isCourseAdmin = $isCoachAllowedToEdit;
            }
        }

        if (!$isCourseAdmin && $sessionCoach) {
            $isCourseAdmin = $isCoachAllowedToEdit;
        }

        if ('true' !== $this->settingsManager->getSetting('course.student_view_enabled', true)) {
            return $isCourseAdmin;
        }

        if ($session) {
            if (Session::READ_ONLY === $sessionVisibility) {
                $isCoachAllowedToEdit = false;
            }

            $isAllowed = 'true' === $this->settingsManager->getSetting('session.allow_coach_to_edit_course_session', true) && $isCoachAllowedToEdit;

            if ($checkStudentView) {
                $isAllowed = $isAllowed && !$studentViewIsActive;
            }
        } elseif ($checkStudentView) {
            $isAllowed = $isCourseAdmin && !$studentViewIsActive;
        } else {
            $isAllowed = $isCourseAdmin;
        }

        return $isAllowed;
    }

    /**
     * Checks whether current user is allowed to create courses.
     */
    public function canCreateCourse(): bool
    {
        /** @var User $user */
        $user = $this->security->getUser();

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isTeacher()) {
            return 'true' === $this->settingsManager->getSetting('workflows.allow_users_to_create_courses', true);
        }

        return $this->requestStack->getSession()->get('is_allowedCreateCourse');
    }
}
