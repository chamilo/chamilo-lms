<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\TrackEDefaultRepository;
use Chamilo\CoreBundle\Repository\ValidationTokenRepository;
use Chamilo\CoreBundle\Service\Security\TemporaryLoginCodeService;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\PasswordUpgradeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Lets a learner log in on the login page with a temporary password (registration.user_temp_password)
 * when the password they typed is not their own: the code accepts the credentials, then it is
 * deleted and the login is recorded as a "user_login_temp_password" event once the login succeeded.
 */
final readonly class TemporaryLoginCodeListener
{
    public const string EVENT_TYPE = 'user_login_temp_password';
    private const string TOKEN_ATTRIBUTE = 'temporary_login_code_token_id';

    public function __construct(
        private TemporaryLoginCodeService $temporaryLoginCodes,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidationTokenRepository $tokenRepository,
        private TrackEDefaultRepository $trackEDefaultRepository,
    ) {}

    /**
     * Runs before CheckCredentialsListener, which then leaves the credentials it finds resolved.
     */
    public function checkPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class) || !$this->temporaryLoginCodes->isEnabled()) {
            return;
        }

        /** @var PasswordCredentials $credentials */
        $credentials = $passport->getBadge(PasswordCredentials::class);
        $user = $passport->getUser();

        // The code would not get a user with two-factor authentication past the second step, and
        // only learners get codes.
        if ($credentials->isResolved()
            || !$user instanceof User
            || $user->getMfaEnabled()
            || !$this->temporaryLoginCodes->canHaveCode($user)
        ) {
            return;
        }

        $token = $this->temporaryLoginCodes->findMatchingToken((int) $user->getId(), $credentials->getPassword());
        if (null === $token || $this->passwordHasher->isPasswordValid($user, $credentials->getPassword())) {
            return;
        }

        $credentials->markResolved();
        $passport->setAttribute(self::TOKEN_ATTRIBUTE, $token->getId());

        // Symfony stores the typed password again when the stored hash is outdated: it must never
        // store the code as the user's password.
        $passport->addBadge(new PasswordUpgradeBadge(''));
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        $tokenId = $passport->getAttribute(self::TOKEN_ATTRIBUTE);
        $user = $passport->getUser();

        if (null === $tokenId || !$user instanceof User) {
            return;
        }

        $token = $this->tokenRepository->find($tokenId);
        if (null !== $token) {
            $this->tokenRepository->remove($token, true);
        }

        $this->trackEDefaultRepository->registerTemporaryLoginCodeLogin(
            $user,
            (string) ($event->getRequest()->getClientIp() ?? '')
        );
    }
}
