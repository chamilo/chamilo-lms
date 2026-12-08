<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\TrackEOnline;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeZone;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TrackEOnline>
 */
class TrackEOnlineRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly SettingsManager $settingsManager,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {
        parent::__construct($registry, TrackEOnline::class);
    }

    public function isUserOnline(int $userId): bool
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();
        $timeLimit = $this->settingsManager->getSetting('display.time_limit_whosonline');

        $onlineTime = new DateTime('now', new DateTimeZone('UTC'));
        $onlineTime->modify("-{$timeLimit} minutes");

        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.loginUserId)')
            ->where('t.loginUserId = :userId')
            ->andWhere('t.accessUrlId = :accessUrlId')
            ->andWhere('t.loginDate >= :limitDate')
            ->setParameter('userId', $userId)
            ->setParameter('accessUrlId', $accessUrl->getId())
            ->setParameter('limitDate', $onlineTime, Types::DATETIME_MUTABLE)
            ->setMaxResults(1)
        ;

        try {
            $count = $qb->getQuery()->getSingleScalarResult();

            return $count > 0;
        } catch (NonUniqueResultException|NoResultException) {
            return false;
        }
    }

    public function createOnlineSession(
        User $user,
        string $userIp,
        int $cId = 0,
        int $sessionId = 0,
        ?int $accessUrlId = null,
    ): void {
        $this->touchOnlineSession($user, $userIp, $cId, $sessionId, $accessUrlId);
    }

    public function touchOnlineSession(
        User $user,
        string $userIp,
        ?int $cId = null,
        ?int $sessionId = null,
        ?int $accessUrlId = null,
    ): void {
        $effectiveAccessUrlId = $accessUrlId ?? (int) $this->accessUrlHelper->getCurrent()->getId();

        // track_e_online stores current presence, not login history: the unique index on
        // (login_user_id, access_url_id) guarantees at most one row per pair, so a single
        // lookup is enough — no need to fetch every row and delete the older duplicates.
        $trackEOnline = $this->findOneBy([
            'loginUserId' => $user->getId(),
            'accessUrlId' => $effectiveAccessUrlId,
        ]);

        if (!$trackEOnline instanceof TrackEOnline) {
            $trackEOnline = new TrackEOnline();
            $trackEOnline->setLoginUserId($user->getId());
            $trackEOnline->setCId($cId ?? 0);
            $trackEOnline->setSessionId($sessionId ?? 0);
        } else {
            // A global SPA heartbeat has no reliable course/session context.
            // Keep the last known context unless the caller explicitly has one.
            if (null !== $cId) {
                $trackEOnline->setCId($cId);
            }

            if (null !== $sessionId) {
                $trackEOnline->setSessionId($sessionId);
            }
        }

        $trackEOnline->setLoginDate(new DateTime('now', new DateTimeZone('UTC')));
        $trackEOnline->setUserIp($userIp);
        $trackEOnline->setAccessUrlId($effectiveAccessUrlId);

        $entityManager = $this->getEntityManager();
        $entityManager->persist($trackEOnline);

        try {
            $entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Two near-simultaneous FIRST heartbeats for the same user/portal both found no
            // existing row and both tried to create one; the other request already marked the
            // user online an instant ago, so there is nothing left to do here.
        }
    }

    /**
     * Ids of the users with the given status that are inside a course right now (track_e_online.c_id is 0 when a
     * user is not in a course).
     *
     * @return int[]
     */
    public function findLoginUserIdsInCourse(int $userStatus): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('o.loginUserId AS userId')
            ->from(TrackEOnline::class, 'o')
            ->innerJoin(User::class, 'u', 'WITH', 'u.id = o.loginUserId')
            ->where('o.cId > 0')
            ->andWhere('u.status = :status')
            ->setParameter('status', $userStatus)
            ->orderBy('o.loginId')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(static fn (array $row): int => (int) $row['userId'], $rows);
    }

    /**
     * Marks the user as outside any course in every portal (the course is set again when the user enters one).
     */
    public function leaveCourse(int $userId): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(TrackEOnline::class, 'o')
            ->set('o.cId', 0)
            ->where('o.loginUserId = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->execute()
        ;
    }

    public function removeOnlineSessionsByUser(int $userId): void
    {
        $sessions = $this->findBy(['loginUserId' => $userId]);

        foreach ($sessions as $session) {
            $this->getEntityManager()->remove($session);
        }

        $this->getEntityManager()->flush();
    }

    public function hasOnlineSessionForUser(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return $this->isUserOnline($userId);
    }
}
