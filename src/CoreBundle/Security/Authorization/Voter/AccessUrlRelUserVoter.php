<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Restricts /api/access_url_rel_users (the relation that defines which access URL/tenant a user
 * belongs to) to a ROLE_GLOBAL_ADMIN acting within their own managed subtree (AccessUrlScopeHelper),
 * matching AccessUrlUsersController — the legacy-replacement endpoint the admin UI actually uses to
 * assign users to a URL. An unrestricted admin (registered at the topmost URL of a tree) may act on
 * any relation. A subtree-scoped admin may only act on a relation whose `url` is one they manage, and
 * only for a user who is already linked to one of their managed URLs — the same rule
 * AccessUrlUsersController::assign() enforces via filterManagedUserIds(), so a scoped admin cannot
 * pull a foreign portal's user (including its admins) into their own URL.
 *
 * @extends Voter<'VIEW'|'CREATE'|'EDIT'|'DELETE', AccessUrlRelUser>
 */
class AccessUrlRelUserVoter extends Voter
{
    public const string VIEW = 'VIEW';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    public function __construct(
        private readonly AccessUrlScopeHelper $accessUrlScope,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::CREATE, self::EDIT, self::DELETE], true)
            && $subject instanceof AccessUrlRelUser;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $currentUser = $token->getUser();
        if (!$currentUser instanceof User) {
            return false;
        }

        if ($this->accessUrlScope->isUnrestricted($currentUser)) {
            return true;
        }

        /** @var AccessUrlRelUser $relation */
        $relation = $subject;
        $url = $relation->getUrl();
        $targetUser = $relation->getUser();

        if (null === $url || null === $url->getId() || null === $targetUser || null === $targetUser->getId()) {
            return false;
        }

        return $this->accessUrlScope->isUrlManaged($currentUser, $url->getId())
            && $this->accessUrlScope->isUserManaged($currentUser, $targetUser->getId());
    }
}
