<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\PermissionHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Roles that the current user may give to the accounts in the user forms.
 */
final class UserRoleOptions
{
    /**
     * The names that the settings use for the statuses.
     */
    private const array STATUSES = [
        'COURSEMANAGER' => COURSEMANAGER,
        'STUDENT' => STUDENT,
        'DRH' => DRH,
        'SESSIONADMIN' => SESSIONADMIN,
        'STUDENT_BOSS' => STUDENT_BOSS,
        'INVITEE' => INVITEE,
    ];

    private const array ROLE_NAMES = [
        'STUDENT' => 'Learner',
        'TEACHER' => 'Teacher',
        'SESSION_MANAGER' => 'Session administrator',
        'HR' => 'Human Resources Manager',
        'ADMIN' => 'Administrator',
        'INVITEE' => 'Invitee',
        'STUDENT_BOSS' => 'Superior (n+1)',
        'QUESTION_MANAGER' => 'Question manager',
        'GLOBAL_ADMIN' => 'Global admin',
    ];

    /**
     * The status of an account is the one of the first of these roles that it has.
     */
    private const array ROLE_STATUSES = [
        'ROLE_GLOBAL_ADMIN' => COURSEMANAGER,
        'ROLE_ADMIN' => COURSEMANAGER,
        'ROLE_SESSION_MANAGER' => COURSEMANAGER,
        'ROLE_TEACHER' => COURSEMANAGER,
        'ROLE_HR' => DRH,
        'ROLE_STUDENT_BOSS' => STUDENT_BOSS,
        'ROLE_INVITEE' => INVITEE,
        'ROLE_STUDENT' => STUDENT,
    ];

    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
        private readonly PermissionHelper $permissionHelper,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * A role as the accounts store it: "teacher" and "ROLE_TEACHER" give "ROLE_TEACHER".
     */
    public static function normalizeRole(string $code): string
    {
        $code = strtoupper(trim($code));

        return str_starts_with($code, 'ROLE_') ? $code : 'ROLE_'.$code;
    }

    /**
     * @param array<int, string> $roles
     */
    public static function getStatusFromRoles(array $roles): int
    {
        $roles = array_map(self::normalizeRole(...), $roles);
        foreach (self::ROLE_STATUSES as $role => $status) {
            if (\in_array($role, $roles, true)) {
                return $status;
            }
        }

        return STUDENT;
    }

    /**
     * Every role of the platform but the anonymous one, whoever the current user is.
     *
     * @return array<string, string> translated names, by the code of the role
     */
    public function getRoleNames(): array
    {
        $names = array_map(fn (string $name): string => $this->translator->trans($name), self::ROLE_NAMES);
        foreach ($this->permissionHelper->getUserRoles() as $code) {
            $names[$code] ??= ucwords(strtolower(str_replace('_', ' ', (string) preg_replace('/^ROLE_/', '', $code))));
        }

        return $names;
    }

    /**
     * @return array<int, string> translated names, by the status
     */
    public function getStatusNames(): array
    {
        return array_map(fn (string $name): string => $this->translator->trans($name), [
            COURSEMANAGER => 'Teacher',
            SESSIONADMIN => 'Sessions administrator',
            DRH => 'Human Resources Manager',
            STUDENT => 'Learner',
            ANONYMOUS => 'Anonymous',
            STUDENT_BOSS => 'Student boss',
            INVITEE => 'Invited',
        ]);
    }

    /**
     * @return array<string, string> translated names, by the code of the role
     */
    public function getOptions(): array
    {
        $statuses = $this->getAllowedStatuses();
        $isAdmin = $this->userHelper->isPlatformAdmin();
        $user = $this->userHelper->getCurrent();
        // Only the global administrators of the topmost URL may make others.
        $canGrantGlobalAdmin = null !== $user && $this->accessUrlScopeHelper->canGrantGlobalAdminRole($user);

        $options = [];
        foreach ($this->getRoleNames() as $code => $label) {
            $role = self::normalizeRole((string) $code);
            // The session administrators have the user forms too.
            $isAllowed = match ($role) {
                'ROLE_GLOBAL_ADMIN' => $canGrantGlobalAdmin,
                'ROLE_ADMIN' => $isAdmin,
                default => true,
            };
            if ($isAllowed && \in_array(self::getStatusFromRoles([$role]), $statuses, true)) {
                $options[$code] = $label;
            }
        }

        return $options;
    }

    /**
     * @param array<int, string> $roles
     */
    public function areAllowed(array $roles): bool
    {
        return [] === array_diff(
            array_map(self::normalizeRole(...), $roles),
            array_map(self::normalizeRole(...), array_map('strval', array_keys($this->getOptions())))
        );
    }

    /**
     * @return array<int, int>
     */
    private function getAllowedStatuses(): array
    {
        $enabled = [];
        if ($this->isEnabled('platform.user_status_show_options_enabled')) {
            $enabled = $this->readStatuses('platform.user_status_show_option');
        }
        if ($this->isEnabled('admin.user_status_option_only_for_admin_enabled') && $this->userHelper->isPlatformAdmin()) {
            $enabled = $this->readStatuses('admin.user_status_option_show_only_for_admin') ?: $enabled;
        }

        return [] === $enabled
            ? array_values(self::STATUSES)
            : array_values(array_intersect_key(self::STATUSES, array_filter($enabled)));
    }

    /**
     * @return array<string, mixed> whether each status is shown, by its name
     */
    private function readStatuses(string $setting): array
    {
        $value = $this->settingsManager->getSetting($setting, true);
        if (!\is_string($value)) {
            return \is_array($value) ? $value : [];
        }

        $decoded = json_decode($value, true) ?? @unserialize($value, ['allowed_classes' => false]);

        return \is_array($decoded) ? $decoded : [];
    }

    private function isEnabled(string $setting): bool
    {
        return 'true' === $this->settingsManager->getSetting($setting, true);
    }
}
