<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CourseBundle\Entity\CGroup;

/**
 * Whether a user may use the tools of a course group, as GroupManager::userHasAccess() decides it.
 *
 * Only the group's own rule: the platform admin and the teachers of the course are let through by
 * the callers, which know the course context.
 */
final class CourseGroupToolAccessHelper
{
    /**
     * A null tool is a resource of a tool without a group state: only the group itself may use it.
     */
    public function isToolOpenTo(?User $user, CGroup $group, ?CourseGroupTool $tool): bool
    {
        if ($user instanceof User && $group->hasTutor($user)) {
            return true;
        }

        if (!$group->getStatus()) {
            return false;
        }

        return match ($tool?->stateIn($group) ?? CGroup::TOOL_PRIVATE) {
            CGroup::TOOL_PUBLIC => true,
            CGroup::TOOL_PRIVATE,
            CGroup::TOOL_PRIVATE_BETWEEN_USERS => $user instanceof User && $group->hasMember($user),
            default => false,
        };
    }

    /**
     * Whether the user may enter the group space: at least one of its tools is open to them.
     */
    public function canBrowse(?User $user, CGroup $group): bool
    {
        foreach (CourseGroupTool::cases() as $tool) {
            if ($this->isToolOpenTo($user, $group, $tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user coaches the course in the session of the request: such a coach uses every
     * group tool of the course, as api_protect_course_group() lets api_is_coach() through.
     */
    public function isCoachInSession(User $user, Course $course, ?Session $session): bool
    {
        return $session instanceof Session
            && $session->hasCourse($course)
            && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course));
    }
}
