<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A user can remove the calendar events sent to them from their own agenda, as an invitation that they decline.
 *
 * @extends Voter<'DELETE', ResourceLink>
 */
class ResourceLinkVoter extends Voter
{
    public const string DELETE = 'DELETE';

    private const string CALENDAR_EVENT_TYPE = 'events';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::DELETE === $attribute && $subject instanceof ResourceLink;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        // The links of the other resource types (an assignment given to a user, for example) are not invitations.
        return $subject->getUser()?->getId() === $user->getId()
            && self::CALENDAR_EVENT_TYPE === $subject->getResourceNode()->getResourceType()->getTitle();
    }
}
