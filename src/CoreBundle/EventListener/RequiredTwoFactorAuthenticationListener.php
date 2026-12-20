<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authenticator\LoginTokenAuthenticator;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final class RequiredTwoFactorAuthenticationListener
{
    public function __construct(
        private readonly TwoFactorPolicy $policy
    ) {}

    public function checkApiPassword(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if ($passport->hasBadge(PasswordCredentials::class) && $passport->getUser() instanceof User && $this->policy->required($passport->getUser())) {
            throw new CustomUserMessageAuthenticationException('Two-factor authentication is required for this account.');
        }
    }

    public function checkLoginToken(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (LoginTokenAuthenticator::SOURCE === $passport->getAttribute('source') && $passport->getUser() instanceof User && $this->policy->required($passport->getUser())) {
            throw new CustomUserMessageAuthenticationException('Two-factor authentication is required for this account.');
        }
    }
}
