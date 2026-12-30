<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Security;

use Chamilo\CoreBundle\Entity\User;
use Closure;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Throwable;

/** Keep the old credential when the configured mailer rejects a forced reset. */
final readonly class WeakPasswordResetTransaction
{
    public function __construct(
        private EntityManagerInterface $entityManager
    ) {}

    /**
     * @param Closure(): bool $updateAndNotify
     */
    public function run(User $user, Closure $updateAndNotify): bool
    {
        $connection = $this->entityManager->getConnection();
        $level = $connection->getTransactionNestingLevel();
        $connection->beginTransaction();

        try {
            // Refresh under a row lock before the caller rechecks eligibility and writes.
            $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if (!$updateAndNotify()) {
                $connection->rollBack();
                $user->eraseCredentials();
                $this->entityManager->refresh($user);

                return false;
            }
            $connection->commit();

            return true;
        } catch (Throwable $exception) {
            if ($connection->getTransactionNestingLevel() > $level) {
                $connection->rollBack();
            }
            $user->eraseCredentials();
            $this->entityManager->clear();
            // Do not expose credentials or transport exception details in the response.
            error_log('Weak password reset transaction failed: '.$exception::class);

            throw new RuntimeException('Password reset could not be completed.');
        }
    }
}
