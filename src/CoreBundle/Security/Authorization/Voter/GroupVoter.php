<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CGroup;
use GroupManager;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<'VIEW'|'EDIT'|'DELETE', CGroup>
 */
class GroupVoter extends Voter
{
    public const string VIEW = 'VIEW';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    private AccessDecisionManagerInterface $accessDecisionManager;
    private RequestStack $requestStack;
    private CourseRepository $courseRepository;

    public function __construct(
        RequestStack $requestStack,
        AccessDecisionManagerInterface $accessDecisionManager,
        CourseRepository $courseRepository
    ) {
        $this->accessDecisionManager = $accessDecisionManager;
        $this->requestStack = $requestStack;
        $this->courseRepository = $courseRepository;
    }

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::VIEW,
            self::EDIT,
            self::DELETE,
        ];

        return $subject instanceof CGroup && \in_array($attribute, $options, true);
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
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
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        /** @var CGroup $group */
        $group = $subject;

        // The group's own course, from the stored tree: the transient parent can be set to any course.
        $course = $this->findCourseOfGroup($group);

        if (null === $course || $course->isHidden()) {
            return false;
        }

        if (Course::REGISTERED === $course->getVisibility()) {
            if (!$course->hasSubscriptionByUser($user)) {
                return false;
            }
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        // Legacy
        // \GroupManager::userHasAccessToBrowse($user->getId(), $group);
        $isTutor = $group->hasTutor($user);

        switch ($attribute) {
            case self::VIEW:
                if ($isTutor) {
                    return true;
                }

                if (!$group->getStatus()) {
                    return false;
                }

                $userIsInGroup = $group->hasMember($user);

                $requestUri = '';
                // Check if user has access in legacy tool.
                $request = $this->requestStack->getCurrentRequest();
                if ($request) {
                    $requestUri = $request->getRequestUri();
                }

                // Every tool needs BOTH of its paths listed: the legacy page and the Vue
                // route it was migrated to. $toolStatus below defaults to TOOL_PUBLIC, so a
                // path that matches nothing grants access — a tool listed only under /main/
                // stops being checked at all once its callers move to /resources/. The wiki
                // was the only one carrying both; the other five were added here for the
                // same reason.
                $tools = [
                    '/main/forum/' => $group->getForumState(),
                    '/resources/forum/' => $group->getForumState(),
                    '/documents/' => $group->getDocState(),
                    '/resources/document/' => $group->getDocState(),
                    '/main/calendar/' => $group->getCalendarState(),
                    '/resources/ccalendarevent' => $group->getCalendarState(),
                    '/main/announcements/' => $group->getAnnouncementsState(),
                    '/resources/announcement/' => $group->getAnnouncementsState(),
                    '/main/work/' => $group->getWorkState(),
                    '/resources/assignment/' => $group->getWorkState(),
                    '/resources/wiki/' => $group->getWikiState(),
                    '/main/wiki/' => $group->getWikiState(),
                    /*'/main/group/group_space' => GroupManager::TOOL_PUBLIC,
                    '/main/inc/ajax/model.ajax.php' => GroupManager::TOOL_PUBLIC,
                    '/main/inc/ajax/announcement.ajax.php' => GroupManager::TOOL_PUBLIC,*/
                    // '/main/chat/' => $group->getAnnouncementsState(),  ??
                ];

                $toolStatus = GroupManager::TOOL_PUBLIC;
                foreach ($tools as $path => $status) {
                    if (str_contains($requestUri, $path)) {
                        $toolStatus = $status;

                        break;
                    }
                }

                switch ($toolStatus) {
                    case GroupManager::TOOL_NOT_AVAILABLE:
                        return false;

                    case GroupManager::TOOL_PUBLIC:
                        return true;

                    case GroupManager::TOOL_PRIVATE:
                        if ($userIsInGroup) {
                            return true;
                        }

                        break;

                    case GroupManager::TOOL_PRIVATE_BETWEEN_USERS:
                        // Only works for announcements for now. Both the legacy path and
                        // its Vue-migrated equivalent must be accepted here, same as the
                        // $tools map above: real requests go through /resources/announcement/
                        // (the Vue route) now, and comparing against /main/announcements/
                        // alone made this branch impossible to satisfy, unconditionally
                        // denying every group member regardless of membership.
                        $isAnnouncementsPath = '/main/announcements/' === $path || '/resources/announcement/' === $path;
                        if ($userIsInGroup && $isAnnouncementsPath) {
                            return true;
                        }

                        break;
                }

                break;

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

    private function findCourseOfGroup(CGroup $group): ?Course
    {
        $courseNode = $group->getResourceNode()?->getParent();
        if (null === $courseNode) {
            return null;
        }

        return $this->courseRepository->findOneBy(['resourceNode' => $courseNode]);
    }
}
