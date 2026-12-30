<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Which sessions the current user can manage.
 */
final class SessionAccessHelper
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
        private readonly SettingsManager $settingsManager,
    ) {}

    /**
     * Whether the user can manage sessions at all: administrators, session administrators, and the teachers
     * when session.allow_teachers_to_create_sessions is on.
     */
    public function canManageSessions(): bool
    {
        return $this->userHelper->isPlatformAdmin()
            || $this->userHelper->hasRole('ROLE_SESSION_MANAGER')
            || ($this->userHelper->hasRole('ROLE_TEACHER') && $this->isEnabled('session.allow_teachers_to_create_sessions'));
    }

    /**
     * Whether the user can manage this session. A session administrator needs to be one of its administrators,
     * unless session.allow_session_admins_to_manage_all_sessions is on, and a teacher its general tutor.
     */
    public function canManage(Session $session): bool
    {
        return $this->canManageSessions() && $this->isInScope($session) && $this->isOwn($session);
    }

    /**
     * Same as canManage(), for a session of the current access URL only.
     */
    public function canManageId(int $sessionId): bool
    {
        $session = $sessionId > 0 ? $this->entityManager->find(Session::class, $sessionId) : null;

        return null !== $session
            && (!$this->accessUrlHelper->isMultiple() || $this->isInUrls($session, [$this->accessUrlHelper->getCurrentId()]))
            && $this->canManage($session);
    }

    /**
     * Whether the session belongs to the current access URL or, for an administrator, to one they manage.
     */
    public function isInScope(Session $session): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $user = $this->getUser();
        if (null === $user) {
            return true;
        }

        if (!$this->userHelper->isPlatformAdmin()) {
            return $this->isInUrls($session, [$this->accessUrlHelper->getCurrentId()]);
        }

        $managedUrlIds = $this->accessUrlScopeHelper->getManagedUrlIds($user);

        return null === $managedUrlIds || $this->isInUrls($session, $managedUrlIds);
    }

    private function isOwn(Session $session): bool
    {
        if ($this->userHelper->isPlatformAdmin()) {
            return true;
        }

        $user = $this->getUser();
        if (null === $user) {
            return false;
        }

        if ($this->userHelper->hasRole('ROLE_SESSION_MANAGER')
            && !$this->isEnabled('session.allow_session_admins_to_manage_all_sessions')
            && !$session->hasUserAsSessionAdmin($user)
        ) {
            return false;
        }

        return !$this->userHelper->hasRole('ROLE_TEACHER')
            || !$this->isEnabled('session.allow_teachers_to_create_sessions')
            || $session->hasUserAsGeneralCoach($user);
    }

    /**
     * @param array<int> $urlIds
     */
    private function isInUrls(Session $session, array $urlIds): bool
    {
        return [] !== $urlIds && $this->entityManager->getRepository(AccessUrlRelSession::class)->count([
            'session' => $session->getId(),
            'url' => array_map('intval', $urlIds),
        ]) > 0;
    }

    /**
     * The current user as known by the entity manager, so it can be compared with the users of a session.
     */
    private function getUser(): ?User
    {
        $userId = $this->userHelper->getCurrentId();

        return $userId > 0 ? $this->entityManager->find(User::class, $userId) : null;
    }

    private function isEnabled(string $setting): bool
    {
        return 'true' === $this->settingsManager->getSetting($setting, true);
    }
}
