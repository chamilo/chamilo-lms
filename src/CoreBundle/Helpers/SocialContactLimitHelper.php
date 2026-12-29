<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Bounds how often one account can contact other users through the social network, so it cannot
 * flood the platform with invitations and messages.
 */
final readonly class SocialContactLimitHelper
{
    public function __construct(
        private RateLimiterFactoryInterface $socialContactLimiter,
        private Security $security,
    ) {}

    /**
     * Counts one contact of $sender and tells whether it is still within the limit.
     */
    public function consume(User $sender): bool
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        return $this->socialContactLimiter->create((string) $sender->getId())->consume()->isAccepted();
    }
}
