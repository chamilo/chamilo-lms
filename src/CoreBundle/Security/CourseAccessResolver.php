<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * Resolves the contextual ROLE_CURRENT_COURSE_* roles a User has within a given
 * Course, optional course Session, and optional CGroup.
 *
 * Pure service: never mutates the User, the security token, or persists anything.
 * It mirrors the relationship logic embedded in CourseVoter / SessionVoter /
 * GroupVoter so that role assignment can happen in a dedicated request listener
 * instead of as a side effect inside Voters.
 */
final class CourseAccessResolver
{
    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly CourseStudentAccessChecker $studentAccessChecker,
    ) {}

    /**
     * @return array<int, string> ROLE_CURRENT_COURSE_* role names the user holds in the given course/session
     */
    public function resolveCourseRoles(User $user, Course $course, ?Session $session = null): array
    {
        if ($course->isHidden()) {
            return [];
        }

        if ($this->studentAccessChecker->isDisabled($user, $course, $session)) {
            return [];
        }

        if ($course->isPublic()) {
            return $this->courseRolesForAccessibleCourse($user, $course);
        }

        if (Course::OPEN_PLATFORM === $course->getVisibility()
            && false === $this->isOpenCourseAccessBlockedForRegisteredUsers()
        ) {
            return $this->courseRolesForAccessibleCourse($user, $course);
        }

        if (null !== $session) {
            // A general coach only has rights on the courses of the session.
            if (($session->hasUserAsGeneralCoach($user) && $session->hasCourse($course))
                || $session->hasCourseCoachInCourse($user, $course)
            ) {
                return [ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER];
            }

            if (Course::CLOSED !== $course->getVisibility()
                && ($session->hasUserInCourse($user, $course, Session::STUDENT)
                    || ($session->hasUserAsHrManager($user) && $session->hasCourse($course)))
            ) {
                return [ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_STUDENT];
            }
        }

        if (Course::REGISTERED === $course->getVisibility()
            && $course->hasSubscriptionByUser($user)
        ) {
            return $this->courseRolesForAccessibleCourse($user, $course);
        }

        // Course::CLOSED is not a full lockout: legacy Chamilo (api_protect_course_script())
        // kept it accessible to the course's own teacher(s) — only HIDDEN, handled above,
        // is admin-only. A closed course's teacher gets no contextual role otherwise, which
        // would 403 them out of their own course tools.
        if (Course::CLOSED === $course->getVisibility() && $course->hasUserAsTeacher($user)) {
            return [ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER];
        }

        return [];
    }

    /**
     * Returns true when a public course must challenge the current visitor for
     * its registration password before granting access.
     */
    public function requiresRegistrationPassword(
        Course $course,
        ?User $user = null,
        ?Session $session = null,
    ): bool {
        if (!$course->isPublic() || '' === trim((string) $course->getRegistrationCode())) {
            return false;
        }

        if (null === $user) {
            return true;
        }

        if ($user->isAdmin()
            || $course->hasUserAsTeacher($user)
            || $course->hasSubscriptionByUser($user)
        ) {
            return false;
        }

        if (null !== $session
            && (
                ($session->hasUserAsGeneralCoach($user) && $session->hasCourse($course))
                || $session->hasCourseCoachInCourse($user, $course)
                || $session->hasUserInCourse($user, $course, Session::STUDENT)
            )
        ) {
            return false;
        }

        return true;
    }

    /**
     * @return array<int, string> ROLE_CURRENT_COURSE_GROUP_* role names the user holds in the given group
     */
    public function resolveGroupRoles(User $user, Course $course, CGroup $group, ?Session $session = null): array
    {
        if ($course->isHidden() || $this->studentAccessChecker->isDisabled($user, $course, $session)) {
            return [];
        }

        if (Course::REGISTERED === $course->getVisibility()
            && false === $course->hasSubscriptionByUser($user)
        ) {
            return [];
        }

        // A Closed course is only open to its teachers and to the coaches of the session.
        if (Course::CLOSED === $course->getVisibility()
            && !$course->hasUserAsTeacher($user)
            && !(null !== $session
                && $session->hasCourse($course)
                && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course)))
        ) {
            return [];
        }

        if ($course->hasUserAsTeacher($user) || $group->hasTutor($user)) {
            return [ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_TEACHER];
        }

        if ($group->hasMember($user)) {
            return [ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_STUDENT];
        }

        return [];
    }

    /**
     * @return array<int, string>
     */
    private function courseRolesForAccessibleCourse(User $user, Course $course): array
    {
        $roles = [ResourceNodeVoter::ROLE_CURRENT_COURSE_STUDENT];

        if ($course->hasUserAsTeacher($user)) {
            $roles[] = ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER;
        }

        return $roles;
    }

    private function isOpenCourseAccessBlockedForRegisteredUsers(): bool
    {
        return filter_var(
            $this->settingsManager->getSetting('course.block_registered_users_access_to_open_course_contents', true),
            FILTER_VALIDATE_BOOLEAN,
        );
    }
}
