<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AgendaHelper;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<'CREATE'|'VIEW'|'EDIT'|'DELETE', CCalendarEvent>
 */
class CCalendarEventVoter extends Voter
{
    public const string CREATE = 'CREATE';
    public const string VIEW = 'VIEW';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly AgendaHelper $agendaHelper,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::CREATE,
            self::VIEW,
            self::EDIT,
            self::DELETE,
        ];

        // if the attribute isn't one we support, return false
        if (!\in_array($attribute, $options, true)) {
            return false;
        }

        // only vote on Post objects inside this voter
        return $subject instanceof CCalendarEvent;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        /** @var User $user */
        $user = $token->getUser();

        if (!$user instanceof UserInterface) {
            return false;
        }

        // Admins have access to everything.
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        /** @var CCalendarEvent $event */
        $event = $subject;

        // @todo check permissions
        switch ($attribute) {
            case self::CREATE:
                // Global events are for administrators only, who were cleared above.
                if ($this->agendaHelper->isGlobalEventRequest()) {
                    return false;
                }

                return $this->agendaHelper->canAddLinks(
                    $this->agendaHelper->getNewEventLinks($event->getResourceLinkArray())
                );

            case self::VIEW:
                if ($event->getCreator() === $user) {
                    return true;
                }

                if ($event->isCollective() && $event->isUserSubscribedToResource($user)) {
                    return true;
                }

                // Published platform events are readable by every authenticated user.
                return $this->isPublishedGlobalEvent($event);

            case self::EDIT:
                if ($event->getCreator() === $user) {
                    return true;
                }

                if ($event->isCollective() && $event->isUserSubscribedToResource($user)) {
                    return true;
                }

                break;

            case self::DELETE:
                if ($event->getCreator() === $user) {
                    return true;
                }

                break;
        }

        return false;
    }

    private function isPublishedGlobalEvent(CCalendarEvent $event): bool
    {
        $resourceNode = $event->getResourceNode();
        if (null === $resourceNode) {
            return false;
        }

        foreach ($resourceNode->getResourceLinks() as $link) {
            if (null === $link->getCourse()
                && null === $link->getSession()
                && null === $link->getGroup()
                && null === $link->getUserGroup()
                && null === $link->getUser()
                && ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()
            ) {
                return true;
            }
        }

        return false;
    }
}
