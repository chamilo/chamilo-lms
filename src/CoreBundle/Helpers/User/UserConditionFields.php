<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\User;

use Chamilo\CoreBundle\Settings\SettingsManager;

/**
 * The extra fields that hold the conditions a user accepted at registration (profile.show_conditions_to_user).
 * Nobody changes them afterwards: neither the user nor an administrator.
 */
final readonly class UserConditionFields
{
    public function __construct(
        private SettingsManager $settingsManager,
    ) {}

    /**
     * @return list<string>
     */
    public function getVariables(): array
    {
        $setting = $this->settingsManager->getDecodedSetting('profile.show_conditions_to_user');
        if (!\is_array($setting) || !isset($setting['conditions'])) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($condition) => \is_array($condition) ? ($condition['variable'] ?? null) : null,
            (array) $setting['conditions']
        )));
    }
}
