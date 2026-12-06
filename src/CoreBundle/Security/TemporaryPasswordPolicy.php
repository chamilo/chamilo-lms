<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** Issues the policy only at explicit administrative password-write sites. */
final readonly class TemporaryPasswordPolicy
{
    public const int MAX_TTL_HOURS = 8760;

    public function __construct(
        private SettingsManager $settingsManager,
        private ClockInterface $clock,
    ) {}

    public function issue(User $user): void
    {
        $force = 'true' === (string) $this->settingsManager->getSetting('security.force_password_change_after_admin_reset', true);
        $hours = (int) $this->settingsManager->getSetting('security.temporary_password_ttl_hours', true);
        $hours = max(0, min(self::MAX_TTL_HOURS, $hours));
        // A positive TTL independently enables temporary credentials. Zero disables
        // expiry; the separate switch can still require renewal without an expiry.
        if (!$force && 0 === $hours) {
            $user->clearTemporaryPassword();

            return;
        }

        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $user->markTemporaryPassword($hours > 0 ? DateTime::createFromImmutable($now->modify('+'.$hours.' hours')) : null);
    }

    public function isExpired(User $user): bool
    {
        return self::expiredAt($user, $this->clock->now());
    }

    public static function expiredAt(User $user, DateTimeInterface $now): bool
    {
        $expiresAt = $user->getPasswordTemporaryExpiresAt();

        return $user->mustChangePassword() && null !== $expiresAt && $expiresAt <= $now;
    }
}
