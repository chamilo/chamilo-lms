<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\TwoFactor;

use InvalidArgumentException;
use JsonException;

use const JSON_THROW_ON_ERROR;

final class TwoFactorForceConfig
{
    /**
     * @return array{roles: list<string>, include_inherited_roles: bool, grace_period_days: int, enforce_for_sso: bool, exempt_usernames: list<string>}
     */
    public static function parse(?string $value, array $knownRoles): array
    {
        $defaults = ['roles' => [], 'include_inherited_roles' => true, 'grace_period_days' => 0, 'enforce_for_sso' => false, 'exempt_usernames' => []];
        if ('' === trim($value ?? '')) {
            return $defaults;
        }

        try {
            $raw = json_decode($value, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid JSON for required 2FA roles.');
        }
        $data = \is_array($raw) ? ['roles' => $raw] : (\is_object($raw) ? get_object_vars($raw) : []);
        if (!isset($data['roles']) || array_diff_key($data, $defaults)) {
            throw new InvalidArgumentException('Required 2FA configuration must contain roles and only supported keys.');
        }
        $config = array_replace($defaults, $data);
        if (!\is_array($config['roles']) || !array_is_list($config['roles']) || [] === $config['roles'] || \count($config['roles']) > 20
            || !\is_bool($config['include_inherited_roles']) || !\is_bool($config['enforce_for_sso'])
            || !\is_int($config['grace_period_days']) || $config['grace_period_days'] < 0 || $config['grace_period_days'] > 90
            || !\is_array($config['exempt_usernames']) || !array_is_list($config['exempt_usernames']) || \count($config['exempt_usernames']) > 50) {
            throw new InvalidArgumentException('Invalid required 2FA roles or option types.');
        }
        $aliases = ['COURSEMANAGER' => 'TEACHER', 'HRM' => 'HR', 'DRH' => 'HR', 'SESSIONADMIN' => 'SESSION_MANAGER'];
        $roles = [];
        foreach ($config['roles'] as $role) {
            if (!\is_string($role)) {
                throw new InvalidArgumentException('Invalid or duplicate required 2FA role.');
            }
            $role = strtoupper(trim($role));
            if (str_starts_with($role, 'ROLE_')) {
                $role = substr($role, 5);
            }
            $role = $aliases[$role] ?? $role;
            if (\in_array($role, ['ANONYMOUS', 'USER', 'ALLOWED_TO_SWITCH'], true) || str_starts_with($role, 'CURRENT_')
                || !\in_array($role, $knownRoles, true) || \in_array('ROLE_'.$role, $roles, true)) {
                throw new InvalidArgumentException('Invalid or duplicate required 2FA role.');
            }
            $roles[] = 'ROLE_'.$role;
        }
        $exemptUsernames = [];
        foreach ($config['exempt_usernames'] as $username) {
            if (!\is_string($username) || '' === trim($username) || \strlen($username) > 255) {
                throw new InvalidArgumentException('Invalid required 2FA exemption.');
            }
            $exemptUsernames[] = $username;
        }

        return [
            'roles' => $roles,
            'include_inherited_roles' => $config['include_inherited_roles'],
            'grace_period_days' => $config['grace_period_days'],
            'enforce_for_sso' => $config['enforce_for_sso'],
            'exempt_usernames' => array_values(array_unique($exemptUsernames)),
        ];
    }
}
