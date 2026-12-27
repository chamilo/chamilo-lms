<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Security\CourseGroupToolAccess;
use Chamilo\CourseBundle\Entity\CGroup;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * VIEW lets a user into the group space. A tool of the group needs the attribute of that tool,
 * from viewToolAttribute().
 *
 * @extends Voter<string, CGroup>
 */
class GroupVoter extends Voter
{
    public const VIEW = 'VIEW';
    public const EDIT = 'EDIT';
    public const DELETE = 'DELETE';
    public const VIEW_TOOL_PREFIX = 'VIEW_GROUP_TOOL_';

    private Security $security;
    private CourseGroupToolAccess $groupToolAccess;
    private CidReqHelper $cidReqHelper;
    private CourseRepository $courseRepository;

    public function __construct(
        Security $security,
        CourseGroupToolAccess $groupToolAccess,
        CidReqHelper $cidReqHelper,
        CourseRepository $courseRepository
    ) {
        $this->security = $security;
        $this->groupToolAccess = $groupToolAccess;
        $this->cidReqHelper = $cidReqHelper;
        $this->courseRepository = $courseRepository;
    }

    public static function viewToolAttribute(CourseGroupTool $tool): string
    {
        return self::VIEW_TOOL_PREFIX.$tool->value;
    }

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::VIEW,
            self::EDIT,
            self::DELETE,
        ];

        return $subject instanceof CGroup
            && (\in_array($attribute, $options, true) || null !== self::toolFromAttribute($attribute));
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token): bool
    {
        /** @var User $user */
        $user = $token->getUser();

        // make sure there is a user object (i.e. that the user is logged in)
        if (!$user instanceof UserInterface) {
            return false;
        }

        if (false === $subject) {
            return false;
        }

        // Admins have access to everything.
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        /** @var CGroup $group */
        $group = $subject;

        // The group's own course, from the stored tree: the transient parent can be set to any course.
        $course = $this->findCourseOfGroup($group);

        if (null === $course || $course->isHidden()) {
            return false;
        }

        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $isCoach = $session instanceof Session
            && $session->hasCourse($course)
            && $user instanceof User
            && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course));

        // The coaches of the course in the current session use every group tool, as the teachers do.
        if ($isCoach && (self::VIEW === $attribute || null !== self::toolFromAttribute($attribute))) {
            return true;
        }

        if (Course::REGISTERED === $course->getVisibility()) {
            if (!$course->hasSubscriptionByUser($user)) {
                return false;
            }
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        // The coaches of the session are the only other users of a Closed course.
        if (Course::CLOSED === $course->getVisibility() && !$isCoach) {
            return false;
        }

        // Legacy
        // \GroupManager::userHasAccessToBrowse($user->getId(), $group);
        $isTutor = $group->hasTutor($user);

        $tool = self::toolFromAttribute($attribute);
        if (null !== $tool) {
            return $this->groupToolAccess->isToolOpenTo($user, $group, $tool);
        }

        switch ($attribute) {
            case self::VIEW:
                return $this->groupToolAccess->canBrowse($user, $group);

            case self::EDIT:
            case self::DELETE:
                if ($isTutor) {
                    return true;
                }

                break;
        }
        // dump("You don't have access to this group!!");

        return false;
    }

    private static function toolFromAttribute(string $attribute): ?CourseGroupTool
    {
        if (!str_starts_with($attribute, self::VIEW_TOOL_PREFIX)) {
            return null;
        }

        return CourseGroupTool::tryFrom(substr($attribute, \strlen(self::VIEW_TOOL_PREFIX)));
    }

    private function findCourseOfGroup(CGroup $group): ?Course
    {
        $courseNode = $group->getResourceNode()?->getParent();
        if (null === $courseNode) {
            return null;
        }

        return $this->courseRepository->findOneBy(['resourceNode' => $courseNode]);
    }
}
