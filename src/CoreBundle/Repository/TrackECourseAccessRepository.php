<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackECourseAccess;
use Chamilo\CoreBundle\Entity\User;
use DateTime;
use DateTimeZone;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ManagerRegistry;
use PauseTraining;

/**
 * @extends ServiceEntityRepository<TrackECourseAccess>
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 */
class TrackECourseAccessRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrackECourseAccess::class);
    }

    /**
     * Ensure the given User is managed by Doctrine.
     */
    private function toManagedUser(User $user): ?User
    {
        $id = (int) $user->getId();
        if ($id <= 0) {
            // do not track access for users without a persisted identifier.
            return null;
        }

        if ($this->getEntityManager()->contains($user)) {
            return $user;
        }

        // Use a reference to avoid an extra database query.
        return $this->getEntityManager()->getReference(User::class, $id);
    }

    /**
     * Users of a course, or of a course in a session, who have not entered it for some days. Those who have paused their
     * training with the PauseTraining plugin are left out.
     *
     * @param int|null $days null for those who have never entered it
     *
     * @return int[]
     */
    public function findInactiveUserIds(int $courseId, int $sessionId, ?int $days): array
    {
        $parameters = ['courseId' => $courseId];
        $subscriptions = 'course_rel_user s';
        $condition = 's.c_id = :courseId';
        if (0 !== $sessionId) {
            $subscriptions = 'session_rel_course_rel_user s';
            $condition .= ' AND s.session_id = :sessionId';
            $parameters['sessionId'] = $sessionId;
        }

        if (null === $days) {
            $join = 's.user_id = a.user_id AND a.c_id = s.c_id';
            if (0 === $sessionId) {
                $join .= ' AND s.relation_type <> :hrm';
                $parameters['hrm'] = COURSE_RELATION_TYPE_HRM;
            }
            $sql = "SELECT DISTINCT s.user_id FROM $subscriptions LEFT JOIN track_e_course_access a ON $join
                    WHERE $condition AND a.login_course_date IS NULL ORDER BY s.user_id";
        } else {
            $sql = "SELECT a.user_id FROM track_e_course_access a INNER JOIN $subscriptions ON s.user_id = a.user_id AND s.c_id = a.c_id
                    WHERE $condition GROUP BY a.user_id HAVING MAX(a.login_course_date) < :limit ORDER BY a.user_id";
            $parameters['limit'] = (new DateTime('-'.$days.' days', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        }

        $userIds = array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn($sql, $parameters));
        $plugin = PauseTraining::create();
        if ([] === $userIds || !$plugin->isEnabled() || 'true' !== $plugin->get('allow_users_to_edit_pause_formation')) {
            return $userIds;
        }

        $paused = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT v.item_id FROM extra_field_values v INNER JOIN extra_field f ON f.id = v.field_id
             WHERE f.variable = 'pause_formation' AND f.item_type = :itemType AND v.field_value = '1' AND v.item_id IN (:userIds)",
            ['itemType' => ExtraField::USER_FIELD_TYPE, 'userIds' => $userIds],
            ['userIds' => ArrayParameterType::INTEGER]
        );

        return array_values(array_diff($userIds, array_map('intval', $paused)));
    }

    /**
     * Get the last registered access by an user.
     */
    public function getLastAccessByUser(?User $user = null): ?TrackECourseAccess
    {
        if (null === $user) {
            return null;
        }

        $lastAccess = $this->findBy(
            [
                'userId' => $user->getId(),
            ],
            [
                'courseAccessId' => 'DESC',
            ],
            1
        );

        if (!empty($lastAccess)) {
            return $lastAccess[0];
        }

        return null;
    }

    /**
     * Find existing access for a user.
     */
    /**
     * The access still running for this user in this course: the latest one, started within the
     * last hour (the legacy session lifetime, as logoutAccess() uses), and not interrupted for
     * longer than $maximumInactiveSeconds. Any older access is closed: prolonging it would count
     * the whole gap, up to weeks for a learner coming back to the course, as time in the course.
     */
    public function findExistingAccess(User $user, int $courseId, int $sessionId, int $maximumInactiveSeconds = 3600): ?TrackECourseAccess
    {
        $userRef = $this->toManagedUser($user);
        if (null === $userRef) {
            return null;
        }

        $now = time();

        return $this->createQueryBuilder('a')
            ->where('a.user = :user AND a.cId = :courseId AND a.sessionId = :sessionId')
            ->andWhere('a.loginCourseDate > :loginLimit')
            ->andWhere('a.logoutCourseDate IS NULL OR a.logoutCourseDate >= :activityLimit')
            ->setParameter('user', $userRef->getId())
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('loginLimit', (new DateTime())->setTimestamp($now - 3600))
            ->setParameter('activityLimit', (new DateTime())->setTimestamp($now - $maximumInactiveSeconds))
            ->orderBy('a.loginCourseDate', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * Update access record.
     */
    public function updateAccess(TrackECourseAccess $access, ?DateTime $countableUntil = null): void
    {
        $now = $countableUntil ?? new DateTime();
        if (
            !$access->getLogoutCourseDate()
            || $now->getTimestamp() - $access->getLogoutCourseDate()->getTimestamp() > 300
        ) {
            $access->setLogoutCourseDate($now);
            $access->setCounter($access->getCounter() + 1);
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Record a new access entry.
     */
    public function recordAccess(User $user, int $courseId, int $sessionId, string $ip): void
    {
        $userRef = $this->toManagedUser($user);
        if (null === $userRef) {
            // do not insert tracking rows for invalid users.
            return;
        }

        $access = new TrackECourseAccess();
        $access->setUser($userRef);
        $access->setCId($courseId);
        $access->setSessionId($sessionId);
        $access->setUserIp($ip);
        $access->setLoginCourseDate(new DateTime());
        $access->setCounter(1);
        $this->getEntityManager()->persist($access);
        $this->getEntityManager()->flush();
    }

    /**
     * Log out user access to a course.
     */
    /**
     * $countableUntil caps the logout time at the last real action plus the allowed inactivity,
     * for a course page left open: leaving the course later does not add the idle time.
     */
    public function logoutAccess(User $user, int $courseId, int $sessionId, string $ip, ?DateTime $countableUntil = null): void
    {
        $userRef = $this->toManagedUser($user);
        if (null === $userRef) {
            // do nothing if user is not persisted/valid.
            return;
        }

        $now = new DateTime('now', new DateTimeZone('UTC'));
        $sessionLifetime = 3600;
        $limitTime = (new DateTime())->setTimestamp(time() - $sessionLifetime);

        $access = $this->createQueryBuilder('a')
            ->where('a.user = :user AND a.cId = :courseId AND a.sessionId = :sessionId')
            ->andWhere('a.loginCourseDate > :limitTime')
            ->setParameter('user', (int) $userRef->getId())
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('limitTime', $limitTime, Types::DATETIME_MUTABLE)
            ->orderBy('a.loginCourseDate', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        $logoutDate = null !== $countableUntil && $countableUntil < $now ? $countableUntil : $now;

        if ($access) {
            if (null === $access->getLogoutCourseDate() || $logoutDate > $access->getLogoutCourseDate()) {
                $access->setLogoutCourseDate($logoutDate);
            }
            $access->setCounter($access->getCounter() + 1);
            $this->getEntityManager()->flush();

            return;
        }

        // Inactive for longer than allowed: there is no time left to record.
        if ($logoutDate < $now) {
            return;
        }

        // No access found or existing access is outside the session lifetime: insert a new access record.
        $newAccess = new TrackECourseAccess();
        $newAccess->setUser($userRef);
        $newAccess->setCId($courseId);
        $newAccess->setSessionId($sessionId);
        $newAccess->setUserIp($ip);
        $newAccess->setLoginCourseDate($now);
        $newAccess->setLogoutCourseDate($now);
        $newAccess->setCounter(1);

        $this->getEntityManager()->persist($newAccess);
        $this->getEntityManager()->flush();
    }

    public function getCourseVisits(Course $course, ?Session $session = null): int
    {
        $qb = $this->createQueryBuilder('tca');

        $qb
            ->select($qb->expr()->count('tca'))
            ->where($qb->expr()->eq('tca.cId', ':courseId'))
            ->setParameter('courseId', $course->getId())
        ;

        if ($session) {
            $qb
                ->andWhere($qb->expr()->eq('tca.sessionId', ':sessionId'))
                ->setParameter('sessionId', $session->getId())
            ;
        }

        try {
            $result = $qb
                ->setMaxResults(1)
                ->getQuery()
                ->getSingleScalarResult()
            ;
        } catch (NonUniqueResultException|NoResultException) {
            $result = 0;
        }

        return (int) $result;
    }

    /**
     * Get the first course access record for a user in a specific session,
     * ordered by login_course_date ASC to ensure we get the earliest access.
     */
    public function findFirstAccessByUserAndSession(User $user, int $sessionId): ?TrackECourseAccess
    {
        $userRef = $this->toManagedUser($user);
        if (null === $userRef) {
            return null;
        }

        return $this->createQueryBuilder('a')
            ->where('a.user = :user AND a.sessionId = :sessionId')
            ->setParameter('user', (int) $userRef->getId())
            ->setParameter('sessionId', $sessionId)
            ->orderBy('a.loginCourseDate', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }
}
