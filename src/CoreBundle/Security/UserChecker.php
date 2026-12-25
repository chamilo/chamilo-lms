<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\User;
use DateTimeImmutable;
use Symfony\Component\Security\Core\Exception\AccountExpiredException;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Rejects inactive, soft-deleted, or expired accounts across Symfony firewalls (GHSA-cg8w-mq2x-5c3h).
 */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        $this->assertAccountUsable($user);
    }

    public function checkPostAuth(UserInterface $user): void
    {
        $this->assertAccountUsable($user);
    }

    private function assertAccountUsable(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if (User::ACTIVE !== $user->getActive()) {
            throw new DisabledException('Account is disabled.');
        }

        $expirationDate = $user->getExpirationDate();
        if (null !== $expirationDate && $expirationDate <= new DateTimeImmutable()) {
            throw new AccountExpiredException('Account has expired.');
        }
    }
}
