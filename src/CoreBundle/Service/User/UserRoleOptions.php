<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;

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

    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {}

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
        foreach (api_get_roles() as $code => $label) {
            $role = api_normalize_role_code((string) $code);
            // The session administrators have the user forms too.
            $isAllowed = match ($role) {
                'ROLE_GLOBAL_ADMIN' => $canGrantGlobalAdmin,
                'ROLE_ADMIN' => $isAdmin,
                default => true,
            };
            if ($isAllowed && \in_array(api_status_from_roles([$role]), $statuses, true)) {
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
            array_map('api_normalize_role_code', $roles),
            array_map('api_normalize_role_code', array_map('strval', array_keys($this->getOptions())))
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
