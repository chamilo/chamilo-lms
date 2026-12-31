<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<'CREATE'|'VIEW'|'EDIT'|'DELETE', Usergroup>
 */
class UsergroupVoter extends Voter
{
    public const string CREATE = 'CREATE';
    public const string VIEW = 'VIEW';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    public function __construct(
        private AccessDecisionManagerInterface $accessDecisionManager,
        private UsergroupRepository $usergroupRepository,
        private SettingsManager $settingsManager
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
        return $subject instanceof Usergroup;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $currentUser = $token->getUser();
        if (!$currentUser instanceof UserInterface) {
            return false;
        }

        /** @var Usergroup $usergroup */
        $usergroup = $subject;

        // A group from another portal is never reachable, admin or not -- checked before the
        // ROLE_ADMIN shortcut below so every attribute and every caller (including
        // MessageByGroupQueryExtension's own isGranted(VIEW, ...) call before listing a group's
        // messages) gets this protection automatically, without needing to remember it per call
        // site. A not-yet-persisted group (no id) has nothing to scope, so it is left to the
        // match() below.
        if (null !== $usergroup->getId() && !$this->usergroupRepository->isGroupInCurrentAccessUrl($usergroup->getId())) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        return match ($attribute) {
            self::CREATE => $this->canCreate($usergroup),
            self::EDIT => $this->canEdit($usergroup, $currentUser),
            self::VIEW => $this->canView($usergroup, $currentUser),
            default => false,
        };
    }

    /**
     * The users create social groups when the platform lets them. The classes are only for administrators. It reads the
     * settings of now, not the ones that the session of the user keeps, as the page that shows the button does.
     */
    private function canCreate(Usergroup $usergroup): bool
    {
        return Usergroup::SOCIAL_CLASS === $usergroup->getGroupType()
            && 'true' === $this->settingsManager->getSetting('social.allow_social_tool', true)
            && 'true' === $this->settingsManager->getSetting('social.allow_students_to_create_groups_in_social', true);
    }

    private function canEdit(Usergroup $usergroup, $currentUser): bool
    {
        return $this->usergroupRepository->isGroupModerator($usergroup->getId(), $currentUser->getId());
    }

    private function canView(Usergroup $usergroup, $currentUser): bool
    {
        if (!$currentUser instanceof User) {
            return false;
        }

        return $this->usergroupRepository->isGroupMember($usergroup->getId(), $currentUser);
    }
}
