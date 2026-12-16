<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final readonly class TemporaryPasswordAuthenticationListener
{
    public function __construct(
        private TemporaryPasswordPolicy $policy
    ) {}

    public function checkPassword(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }
        $user = $passport->getUser();
        if ($user instanceof User && $this->policy->isExpired($user)) {
            throw new CustomUserMessageAuthenticationException('This temporary password has expired. Contact an administrator or request a password reset.');
        }
    }

    public function checkNonInteractive(CheckPassportEvent $event): void
    {
        $user = $event->getPassport()->getUser();
        if ($user instanceof User && $user->mustChangePassword()) {
            throw new CustomUserMessageAuthenticationException('Password change required.');
        }
    }
}
