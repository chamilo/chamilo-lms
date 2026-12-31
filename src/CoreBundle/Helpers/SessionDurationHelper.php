<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\TrackECourseAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Time that a user has left in a session that lasts a number of days from the first access of each user.
 */
final class SessionDurationHelper
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * Negative when the time is over, and all the days before the first access.
     *
     * @param int $duration days of the session, without those added to the user
     */
    public function getDaysLeft(int $sessionId, int $duration, int $userId): int
    {
        $duration += $this->getExtraDays($sessionId, $userId);
        $firstAccess = $this->getFirstAccess($sessionId, $userId);
        if (null === $firstAccess) {
            return $duration;
        }

        return (int) round(($firstAccess + $duration * 86400 - time()) / 86400);
    }

    /**
     * Days added to the session for this user only.
     */
    public function getExtraDays(int $sessionId, int $userId): int
    {
        $days = $this->entityManager->createQueryBuilder()
            ->select('sru.duration')
            ->from(SessionRelUser::class, 'sru')
            ->where('sru.session = :session')
            ->andWhere('sru.user = :user')
            ->setParameter('session', $sessionId)
            ->setParameter('user', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return (int) ($days[0] ?? 0);
    }

    /**
     * Timestamp of the first time that the user entered a course of the session.
     */
    public function getFirstAccess(int $sessionId, int $userId): ?int
    {
        $date = $this->entityManager->createQueryBuilder()
            ->select('MIN(a.loginCourseDate)')
            ->from(TrackECourseAccess::class, 'a')
            ->where('a.sessionId = :session')
            ->andWhere('a.user = :user')
            ->setParameter('session', $sessionId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        // The database has the dates in UTC.
        return null === $date ? null : (int) strtotime($date.' UTC');
    }
}
