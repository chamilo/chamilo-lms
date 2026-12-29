<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Limits the password attempts against one account whatever address they come from. The firewalls'
 * login_throttling counts per address, so it does not stop guessing spread over many addresses.
 * The block is temporary and the account is not disabled.
 */
final readonly class LoginAccountThrottlingSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private RateLimiterFactory $loginAccountLimiter,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            // After the user loader is set, before the password is checked.
            CheckPassportEvent::class => ['onCheckPassport', 512],
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport instanceof Passport || !$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }

        $key = $this->getKey($passport);
        if (null === $key) {
            return;
        }

        // The attempt is counted before the check, so parallel requests cannot all pass.
        $limit = $this->loginAccountLimiter->create($key)->consume(1);
        if (!$limit->isAccepted()) {
            $seconds = $limit->getRetryAfter()->getTimestamp() - time();

            throw new TooManyLoginAttemptsAuthenticationException((int) max(1, ceil($seconds / 60)));
        }
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport instanceof Passport || !$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }

        $key = $this->getKey($passport);
        if (null !== $key) {
            $this->loginAccountLimiter->create($key)->reset();
        }
    }

    /**
     * The same account is reached by its username or its e-mail address, so it is keyed by id when found.
     */
    private function getKey(Passport $passport): ?string
    {
        $badge = $passport->getBadge(UserBadge::class);
        if (!$badge instanceof UserBadge) {
            return null;
        }

        try {
            $user = $badge->getUser();
        } catch (AuthenticationException) {
            $user = null;
        }

        return $user instanceof User
            ? 'id-'.$user->getId()
            : 'name-'.sha1(mb_strtolower(trim($badge->getUserIdentifier())));
    }
}
