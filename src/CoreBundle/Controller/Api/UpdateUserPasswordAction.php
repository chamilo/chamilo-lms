<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use Event;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Dedicated admin/self password-reset endpoint (PATCH /api/users/{id}/password), replacing
 * the "update_user_password" webservice action requested in issue #6695. The generic
 * PATCH /api/users/{id} (with a "plainPassword" field) already lets a caller set a
 * password as a side effect, but it enforces neither the platform's password-strength
 * policy nor the "force change at next login" flag below.
 *
 * Access-URL scoping of *who* may reach this action for a given target user is enforced
 * upstream by UserVoter::EDIT (this operation's security expression), so it is not
 * duplicated here. UserVoter::EDIT grants a user access to their own account
 * unconditionally, so when the caller IS the target user, this action additionally
 * requires their current password (a transiently-hijacked session, e.g. via a stolen
 * token or an XSS payload, must not be able to lock the real owner out by setting a new
 * password without ever knowing the old one) — an admin changing someone else's
 * password is not asked for it.
 */
#[AsController]
final readonly class UpdateUserPasswordAction
{
    public function __construct(
        private UserRepository $userRepository,
        private PasswordPolicyValidator $passwordPolicyValidator,
        private SettingsManager $settingsManager,
        private UserHelper $userHelper,
        private RateLimiterFactory $userPasswordChangeLimiter,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(User $user, Request $request): User
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (!\is_array($payload)) {
            throw new BadRequestHttpException('Invalid JSON body.');
        }

        $password = $payload['password'] ?? null;
        if (!\is_string($password) || '' === $password) {
            throw new BadRequestHttpException('Missing "password".');
        }

        $currentUser = $this->userHelper->getCurrent();
        if (null !== $currentUser && (int) $currentUser->getId() === (int) $user->getId()) {
            // Reserve the token up front, before the password check runs, so two concurrent
            // requests cannot both pass a "peek" and only pay for it afterwards.
            $limiter = $this->userPasswordChangeLimiter->create('user-'.(string) $user->getId());
            if (!$limiter->consume(1)->isAccepted()) {
                $this->logger->warning('Self-service password change blocked by rate limit.', ['user_id' => $user->getId()]);

                throw new TooManyRequestsHttpException(null, 'Too many attempts. Please try again later.');
            }

            $currentPassword = $payload['currentPassword'] ?? null;
            if (!\is_string($currentPassword) || '' === $currentPassword
                || !$this->userRepository->isPasswordValid($user, $currentPassword)
            ) {
                $this->logger->warning('Self-service password change rejected: current password incorrect.', ['user_id' => $user->getId()]);

                throw new BadRequestHttpException('The current password is missing or incorrect.');
            }

            if ($this->userRepository->isPasswordValid($user, $password)) {
                throw new BadRequestHttpException('The new password must be different from the current one.');
            }

            $limiter->reset();
        }

        $forceChange = (bool) ($payload['forcePasswordChangeAtNextLogin'] ?? false);

        if ('true' === (string) $this->settingsManager->getSetting('security.check_password', true)) {
            $errors = $this->passwordPolicyValidator->validate($password);
            if ([] !== $errors) {
                throw new UnprocessableEntityHttpException(implode(' ', $errors));
            }
        }

        $user->setPlainPassword($password);
        $user->setPasswordUpdatedAt(new DateTime());
        $user->setPasswordRequestedAt($forceChange ? new DateTime() : null);

        $this->userRepository->updateUser($user);

        Event::addEvent(LOG_USER_PASSWORD_UPDATE, LOG_USER_ID, $user->getId());

        return $user;
    }
}
