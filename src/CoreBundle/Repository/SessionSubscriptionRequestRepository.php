<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SessionSubscriptionRequest>
 */
class SessionSubscriptionRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SessionSubscriptionRequest::class);
    }

    public function findPending(User $user, Session $session, AccessUrl $accessUrl): ?SessionSubscriptionRequest
    {
        return $this->findOneBy([
            'user' => $user,
            'session' => $session,
            'accessUrl' => $accessUrl,
            'status' => SessionSubscriptionRequest::PENDING,
        ]);
    }
}
