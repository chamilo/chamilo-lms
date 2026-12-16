<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\InsertIfAbsentHelper;
use Chamilo\CoreBundle\Helpers\PermissionHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final class TwoFactorPolicy
{
    public const string PROOF = 'chamilo_2fa_proof';
    public const string SSO = 'chamilo_2fa_sso';
    public const string POSTPONED = 'chamilo_2fa_postponed';

    public function __construct(
        private readonly SettingsManager $settings,
        private readonly PermissionHelper $permissions,
        #[Autowire(service: 'security.role_hierarchy')]
        private readonly RoleHierarchyInterface $hierarchy,
        private readonly AccessUrlHelper $urls,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requests,
        private readonly TwoFactorAudit $audit,
    ) {}

    public function config(): array
    {
        $request = $this->requests->getMainRequest();
        if ($request?->attributes->has('_chamilo_two_factor_config')) {
            return $request->attributes->get('_chamilo_two_factor_config');
        }
        $raw = (string) $this->settings->getSetting('security.2fa_force_roles', true);

        try {
            $config = TwoFactorForceConfig::parse($raw, '' === trim($raw) ? [] : $this->permissions->getUserRoles());
        } catch (InvalidArgumentException) {
            $this->logger->error('Invalid required 2FA configuration.', ['access_url' => $this->urlId()]);

            $config = TwoFactorForceConfig::parse('', []);
        }
        $request?->attributes->set('_chamilo_two_factor_config', $config);

        return $config;
    }

    public function urlId(): int
    {
        return (int) ($this->urls->getCurrent()?->getId() ?? 1);
    }

    public function enabled(): bool
    {
        $request = $this->requests->getMainRequest();
        if ($request?->attributes->has('_chamilo_two_factor_enabled')) {
            return (bool) $request->attributes->get('_chamilo_two_factor_enabled');
        }
        $enabled = 'true' === $this->settings->getSetting('security.2fa_enable', true);
        $request?->attributes->set('_chamilo_two_factor_enabled', $enabled);

        return $enabled;
    }

    public function enrolled(User $user): bool
    {
        return $user->getMfaEnabled() && '' !== (string) $user->getMfaSecret();
    }

    public function required(User $user, ?TokenInterface $token = null): bool
    {
        if (!$this->enabled() || !$user->getId()) {
            return false;
        }
        $config = $this->config();
        if ($this->connection->fetchOne('SELECT 1 FROM user_two_factor_requirement WHERE user_id = ? AND access_url_id = 0', [$user->getId()])) {
            return true;
        }
        $roles = array_values(array_diff($user->getRoles(), $user->getTemporaryRoles(), User::CONTEXT_ROLES));
        if ($config['include_inherited_roles']) {
            $roles = $this->hierarchy->getReachableRoleNames($roles);
        }
        $matches = [] !== array_intersect($roles, $config['roles']);
        if (!$matches) {
            $params = [$user->getId(), $this->urlId()];
            if ($this->connection->fetchOne('SELECT 1 FROM user_two_factor_requirement WHERE user_id = ? AND access_url_id = ?', $params)) {
                $this->connection->executeStatement('DELETE FROM user_two_factor_requirement WHERE user_id = ? AND access_url_id = ?', $params);
            }

            return false;
        }
        if (\in_array($user->getUserIdentifier(), $config['exempt_usernames'], true)) {
            $this->audit->throttled('user_2fa_exempt_used', (int) $user->getId());

            return false;
        }
        if (!$config['enforce_for_sso'] && $token?->hasAttribute(self::SSO) && $token->getAttribute(self::SSO) === $user->getId()) {
            return false;
        }
        if (!$this->enrolled($user)) {
            $inserted = InsertIfAbsentHelper::insert(
                $this->connection,
                'user_two_factor_requirement',
                ['user_id' => $user->getId(), 'access_url_id' => $this->urlId(), 'required_since' => $this->clock->now()->getTimestamp()],
                ['user_id', 'access_url_id'],
            );
            if ($inserted) {
                $this->audit->record('user_2fa_enrolment_required', (int) $user->getId());
            }
        }

        return true;
    }

    public function verified(User $user, ?TokenInterface $token): bool
    {
        return $this->enrolled($user) && $token?->hasAttribute(self::PROOF)
            && $token->getAttribute(self::PROOF) === $this->proof($user);
    }

    public function markVerified(User $user, TokenInterface $token): void
    {
        if ($this->enrolled($user)) {
            $token->setAttribute(self::PROOF, $this->proof($user));
        }
    }

    private function proof(User $user): string
    {
        return hash('sha256', $user->getId().'|'.$user->getMfaSecret());
    }

    public function graceDeadline(User $user): ?int
    {
        $days = $this->config()['grace_period_days'];
        if (0 === $days || $this->enrolled($user) || $this->connection->fetchOne('SELECT 1 FROM user_two_factor_requirement WHERE user_id = ? AND access_url_id = 0', [$user->getId()])) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        $params = [$user->getId(), $this->urlId()];
        InsertIfAbsentHelper::insert(
            $this->connection,
            'user_two_factor_requirement',
            ['user_id' => $user->getId(), 'access_url_id' => $this->urlId(), 'required_since' => $now],
            ['user_id', 'access_url_id'],
        );
        $since = (int) $this->connection->fetchOne('SELECT required_since FROM user_two_factor_requirement WHERE user_id = ? AND access_url_id = ?', $params);

        return $since + $days * 86400;
    }

    public function mayPostpone(User $user): bool
    {
        $deadline = $this->graceDeadline($user);

        return null !== $deadline && $deadline > $this->clock->now()->getTimestamp();
    }

    public function postponed(User $user, TokenInterface $token): bool
    {
        return $token->hasAttribute(self::POSTPONED) && $token->getAttribute(self::POSTPONED) === $this->urlId() && $this->mayPostpone($user);
    }

    public function restricted(User $user, TokenInterface $token): bool
    {
        return $this->required($user, $token) && !$this->verified($user, $token) && !$this->postponed($user, $token);
    }
}
