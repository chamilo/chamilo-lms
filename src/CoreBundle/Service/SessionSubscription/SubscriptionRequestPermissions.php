<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The single place saying who may decide on subscription requests. Only platform administrators,
 * session administrators and the learner's student boss can.
 */
final class SubscriptionRequestPermissions
{
    public const string SCOPE_ALL = 'all';
    public const string SCOPE_OWN = 'own';
    public const string SCOPE_NONE = 'none';

    public function __construct(
        private readonly Security $security,
        private readonly SettingsManager $settingsManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserRepository $userRepository,
    ) {}

    /**
     * Which sessions of the current access URL the user administers: all of them, only the ones
     * where they are session administrator, or none.
     */
    public function adminScope(User $user): string
    {
        if ($this->security->isGrantedForUser($user, 'ROLE_ADMIN')) {
            return self::SCOPE_ALL;
        }

        if (!$this->security->isGrantedForUser($user, 'ROLE_SESSION_MANAGER')) {
            return self::SCOPE_NONE;
        }

        return 'true' === $this->settingsManager->getSetting('session.allow_session_admins_to_manage_all_sessions', true)
            ? self::SCOPE_ALL
            : self::SCOPE_OWN;
    }

    public function isAdminOfSession(User $user, Session $session): bool
    {
        return match ($this->adminScope($user)) {
            self::SCOPE_ALL => true,
            self::SCOPE_OWN => $session->hasUserAsSessionAdmin($user),
            default => false,
        };
    }

    public function canDecideAsAdmin(User $user, SessionSubscriptionRequest $request): bool
    {
        return $request->getAccessUrl()->getId() === $this->accessUrlHelper->getCurrent()?->getId()
            && $this->isAdminOfSession($user, $request->getSession());
    }

    public function canDecideAsBoss(User $user, SessionSubscriptionRequest $request): bool
    {
        return $this->userRepository->isUserBossOfStudent((int) $request->getUser()->getId(), (int) $user->getId());
    }
}
