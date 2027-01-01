<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\User;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Settings\SettingsManager;

/**
 * Says when users must confirm their password to change their own e-mail address.
 */
final readonly class OwnEmailChangePolicy
{
    public function __construct(
        private SettingsManager $settingsManager,
    ) {}

    /**
     * Users of an external authentication source only have no password to confirm.
     */
    public function requiresPassword(User $user): bool
    {
        return 'true' !== $this->settingsManager->getSetting('profile.allow_users_to_change_email_with_no_password', true)
            && $user->hasAuthSourceByAuthentication(UserAuthSource::PLATFORM);
    }
}
