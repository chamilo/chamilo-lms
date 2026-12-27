<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\User;
use DateTime;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\JWTAuthenticator;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * An account that is inactive or expired must not get a JWT, nor use one it already has, nor log in
 * through an identity provider. The logins with a password on the website (platform and LDAP) do this
 * check themselves, in SecurityController::loginJson(), with their own messages.
 */
final class AccountStatusListener
{
    public function onApiPassport(CheckPassportEvent $event): void
    {
        if ($event->getPassport()->hasBadge(PasswordCredentials::class)) {
            $this->assertAccountUsable($event);
        }

        $this->onJwtPassport($event);
    }

    public function onJwtPassport(CheckPassportEvent $event): void
    {
        if ($event->getAuthenticator() instanceof JWTAuthenticator) {
            $this->assertAccountUsable($event);
        }
    }

    public function onMainPassport(CheckPassportEvent $event): void
    {
        if (!$event->getPassport()->hasBadge(PasswordCredentials::class)) {
            $this->assertAccountUsable($event);
        }
    }

    private function assertAccountUsable(CheckPassportEvent $event): void
    {
        $user = $event->getPassport()->getUser();

        if (!$user instanceof User) {
            return;
        }

        if (User::ACTIVE !== $user->getActive()) {
            throw new CustomUserMessageAuthenticationException('The account is not active.');
        }

        $expirationDate = $user->getExpirationDate();
        if (null !== $expirationDate && $expirationDate <= new DateTime()) {
            throw new CustomUserMessageAuthenticationException('The account has expired.');
        }
    }
}
