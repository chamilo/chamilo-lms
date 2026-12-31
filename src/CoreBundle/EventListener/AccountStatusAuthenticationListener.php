<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\User;
use DateTime;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\JsonLoginAuthenticator;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * SecurityController::loginJson() refuses a disabled, soft-deleted or expired account, but it
 * is the only place that did: the api firewall's json_login (/api/authentication_token) issued
 * a valid JWT regardless, and that JWT, like the main firewall's own, re-authenticated the same
 * account on every later request with no such check either (authz-core-01).
 *
 * No dispatcher is set, so this bubbles to every firewall's own CheckPassportEvent dispatcher
 * (see RegisterGlobalSecurityEventListenersPass). It is the backstop of AccountStatusListener, which
 * runs first and only covers some firewalls and kinds of login: the LDAP password login, for one, is
 * only checked here. JSON logins are left to AccountStatusListener on the api firewall and to
 * SecurityController::loginJson() on the main one, so that each keeps its message.
 */
final readonly class AccountStatusAuthenticationListener
{
    public function checkAccountStatus(CheckPassportEvent $event): void
    {
        if ($event->getAuthenticator() instanceof JsonLoginAuthenticator) {
            return;
        }

        $user = $event->getPassport()->getUser();
        if (!$user instanceof User) {
            return;
        }

        if (User::ACTIVE !== $user->getActive()) {
            $message = User::INACTIVE === $user->getActive()
                ? 'Your account has not been activated.'
                : 'Invalid credentials. Please try again or contact support if you continue to experience issues.';

            throw new CustomUserMessageAuthenticationException($message);
        }

        if (null !== $user->getExpirationDate() && $user->getExpirationDate() <= new DateTime()) {
            throw new CustomUserMessageAuthenticationException('Your account has expired.');
        }
    }
}
