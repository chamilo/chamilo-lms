<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

use const COURSEMANAGER;
use const STUDENT;

/**
 * Centralized authorization policy for "login as" / Symfony switch_user impersonation.
 *
 * This service is the single source of truth — both the modern SwitchUserSubscriber
 * (Symfony firewall) and the legacy api_can_login_as() helper delegate here.
 *
 * Policy mirrors the historical Chamilo rules:
 *  1. Self-impersonation is forbidden.
 *  2. Target is a platform admin -> only a platform admin may impersonate, and only a global
 *     one when the target is a global platform admin.
 *  3. Impersonator is a platform admin -> may impersonate any other user. With several access
 *     URLs, only the users they may edit, see AccessUrlScopeHelper::canEditUser().
 *  4. Impersonator is a session administrator (ROLE_SESSION_MANAGER) -> may impersonate
 *     only users with status STUDENT, plus COURSEMANAGER when the setting
 *     session.allow_session_admin_login_as_teacher is enabled, and only when the target is
 *     assigned to the current access URL (nobody else can log in there).
 *  5. Impersonator is a HR manager (ROLE_HR / DRH) -> may impersonate ONLY users they
 *     follow directly via the UserRelUser RRHH relation, only when the target is assigned
 *     to the current access URL, and only when the target holds no
 *     privilege the DRH itself lacks. Merely belonging to a session the DRH coaches does
 *     NOT grant impersonation rights, and a followed user with higher privileges (session
 *     admin, platform admin, etc.) can never be impersonated.
 *  6. Default deny.
 */
final class LoginAsAuthorizationChecker
{
    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly UserRepository $userRepository,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
    ) {}

    /**
     * Returns true when $impersonator is allowed to switch into $target.
     */
    public function canLoginAs(User $impersonator, User $target): bool
    {
        // Rule 1: no self-impersonation.
        if ($impersonator->getId() === $target->getId()) {
            return false;
        }

        // Rules 2 and 3: the impersonator is a platform admin.
        if ($this->isPlatformAdmin($impersonator)) {
            return $this->canAdminLoginAs($impersonator, $target);
        }

        // Rule 2: nobody else may impersonate a platform admin.
        if ($this->isPlatformAdmin($target)) {
            return false;
        }

        // Rule 4: session administrator path.
        if ($impersonator->isSessionAdmin()) {
            return $this->canSessionAdminLoginAs($impersonator, $target);
        }

        // Rule 5: HR manager (DRH) path.
        if ($impersonator->isHRM()) {
            return $this->canHrmLoginAs($impersonator, $target);
        }

        // Rule 6: default deny.
        return false;
    }

    /**
     * Replicates api_is_platform_admin_by_id(): user is registered as platform admin.
     */
    private function isPlatformAdmin(User $user): bool
    {
        return $user->isAdmin() || $user->isSuperAdmin();
    }

    /**
     * To log in as a user gives everything that the account can do, so an admin may only do it with the accounts
     * they may edit. In particular, a global admin of a child access URL must not become a global admin of the
     * main one. With a single access URL there is no scope, and an admin may not even be registered on it.
     */
    private function canAdminLoginAs(User $impersonator, User $target): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return $impersonator->isSuperAdmin() || !$target->isSuperAdmin();
        }

        return $this->accessUrlScope->canManageAccount($impersonator, $target)
            && $this->accessUrlScope->canEditUser($impersonator, $target);
    }

    /**
     * Session admin (ROLE_SESSION_MANAGER) may login as users with status STUDENT,
     * extended to COURSEMANAGER (teacher) when the platform setting allows it.
     */
    private function canSessionAdminLoginAs(User $impersonator, User $target): bool
    {
        $allowed = [STUDENT];

        if ('true' === (string) $this->settingsManager->getSetting('session.allow_session_admin_login_as_teacher')) {
            $allowed[] = COURSEMANAGER;
        }

        if (!\in_array((int) $target->getStatus(), $allowed, true)) {
            return false;
        }

        if (!$this->isAssignedToCurrentUrl($target)) {
            return false;
        }

        // The setting accepts the teacher role itself, but no other role that the session admin lacks.
        return !$this->targetHasHigherPrivileges(
            $impersonator,
            $target,
            \in_array(COURSEMANAGER, $allowed, true) ? ['ROLE_TEACHER'] : [],
        );
    }

    private function isAssignedToCurrentUrl(User $user): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $currentUrlId = $this->accessUrlHelper->getCurrent()?->getId();

        return $user->getPortals()->exists(
            static fn (int $key, AccessUrlRelUser $portal): bool => $portal->getUrl()?->getId() === $currentUrlId
        );
    }

    /**
     * HR manager (ROLE_HR / DRH) may login as a user only when ALL hold:
     *  - the user is assigned to the current access URL,
     *  - the user is followed directly via the UserRelUser RRHH relation (legacy parity:
     *    belonging to a session the DRH coaches is intentionally NOT enough), and
     *  - the user does not hold any privilege the DRH lacks, so impersonation can never be
     *    used to escalate privileges (e.g. a followed session admin or admin is refused).
     *
     * The RRHH lookup goes through UserRepository (Doctrine) instead of the legacy
     * UserManager helper, so the policy no longer depends on the legacy Container being
     * bootstrapped — which the Symfony firewall has not yet done when switch_user fires.
     */
    private function canHrmLoginAs(User $impersonator, User $target): bool
    {
        if (!$this->userRepository->isUserFollowedByHrm((int) $target->getId(), (int) $impersonator->getId())) {
            return false;
        }

        if (!$this->isAssignedToCurrentUrl($target)) {
            return false;
        }

        return !$this->targetHasHigherPrivileges($impersonator, $target);
    }

    /**
     * Whether $target holds at least one (hierarchy-expanded) role that $impersonator does
     * not have. Used as a privilege-escalation guard for non-admin impersonators.
     *
     * @param string[] $acceptedRoles roles that $target may hold even when $impersonator does not
     */
    private function targetHasHigherPrivileges(User $impersonator, User $target, array $acceptedRoles = []): bool
    {
        $impersonatorRoles = $this->roleHierarchy->getReachableRoleNames([...$impersonator->getRoles(), ...$acceptedRoles]);
        $targetRoles = $this->roleHierarchy->getReachableRoleNames($target->getRoles());

        return [] !== array_diff($targetRoles, $impersonatorRoles);
    }
}
