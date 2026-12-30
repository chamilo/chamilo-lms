<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpView;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SessionRelCourseRelUser>
 */
class SessionRelCourseRelUserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SessionRelCourseRelUser::class);
    }

    /**
     * The caller supplies only sessions editable in this portal. Fetch the users
     * with their subscriptions so rendering the names needs no per-coach lookup.
     *
     * @param list<int> $sessionIds
     *
     * @return array<int, array<int, User>> Indexed by session ID and then user ID
     */
    public function findCourseCoachesBySession(int $courseId, array $sessionIds, int $portalId): array
    {
        if ([] === $sessionIds) {
            return [];
        }

        $subscriptions = $this->createQueryBuilder('r')
            ->addSelect('u')
            ->innerJoin('r.user', 'u')
            ->innerJoin('u.portals', 'p')
            ->where('r.course = :course')
            ->andWhere('IDENTITY(r.session) IN (:sessions)')
            ->andWhere('r.status = :status')
            ->andWhere('p.url = :portal')
            ->setParameter('course', $courseId)
            ->setParameter('sessions', $sessionIds)
            ->setParameter('status', Session::COURSE_COACH)
            ->setParameter('portal', $portalId)
            ->orderBy('u.id', 'ASC')
            ->getQuery()->getResult()
        ;

        $coaches = [];
        foreach ($subscriptions as $subscription) {
            $user = $subscription->getUser();
            $coaches[(int) $subscription->getSession()->getId()][(int) $user->getId()] = $user;
        }

        return $coaches;
    }

    /**
     * Retrieves users from a course session and their LP progress.
     */
    public function getSessionCourseUsers(int $courseId, array $lpIds): array
    {
        $qb = $this->createQueryBuilder('scu')
            ->select('u.id AS userId, c.title AS courseTitle, lp.iid AS lpId, COALESCE(lpv.progress, 0) AS progress, IDENTITY(scu.session) AS sessionId')
            ->innerJoin('scu.user', 'u')
            ->innerJoin('scu.course', 'c')
            ->leftJoin(CLpView::class, 'lpv', Join::ON, 'lpv.user = u.id AND lpv.course = scu.course AND lpv.lp IN (:lpIds)')
            ->leftJoin(CLp::class, 'lp', Join::ON, 'lp.iid IN (:lpIds)')
            ->innerJoin('lp.resourceNode', 'rn')
            ->where('scu.course = :courseId')
            ->andWhere('rn.parent = c.resourceNode')
            ->andWhere('(lpv.progress < 100 OR lpv.progress IS NULL)')
            ->setParameter('courseId', $courseId)
            ->setParameter('lpIds', $lpIds)
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * Ids of the users of a session with this status: in one course, or in any of them.
     *
     * @param int $status Session::STUDENT or Session::COURSE_COACH
     *
     * @return list<int>
     */
    public function getUserIds(int $sessionId, ?int $courseId, int $status): array
    {
        $qb = $this->createQueryBuilder('scru')
            ->select('DISTINCT IDENTITY(scru.user) AS userId')
            ->where('scru.session = :session')
            ->andWhere('scru.status = :status')
            ->setParameter('session', $sessionId)
            ->setParameter('status', $status)
            ->orderBy('userId', 'ASC')
        ;
        if (null !== $courseId) {
            $qb->andWhere('scru.course = :course')->setParameter('course', $courseId);
        }

        return array_map('intval', $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * Statuses of a user in a course of a session: one user can be both student and tutor.
     *
     * @return list<int>
     */
    public function getUserStatuses(int $sessionId, int $courseId, int $userId): array
    {
        $statuses = $this->createQueryBuilder('scru')
            ->select('scru.status')
            ->where('scru.session = :session')
            ->andWhere('scru.course = :course')
            ->andWhere('scru.user = :user')
            ->setParameter('session', $sessionId)
            ->setParameter('course', $courseId)
            ->setParameter('user', $userId)
            ->orderBy('scru.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $statuses);
    }

    /**
     * Users of a course of the session who are in the session and in the URL. Those who only manage it do not count.
     */
    public function countUsersInUrl(int $sessionId, int $courseId, int $accessUrlId): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(DISTINCT r.user)')
            ->innerJoin(SessionRelUser::class, 'su', Join::WITH, 'su.user = r.user AND su.session = r.session')
            ->innerJoin(AccessUrlRelUser::class, 'a', Join::WITH, 'a.user = r.user')
            ->where('r.session = :session')
            ->andWhere('r.course = :course')
            ->andWhere('su.relationType <> :relationType')
            ->andWhere('a.url = :url')
            ->setParameter('session', $sessionId)
            ->setParameter('course', $courseId)
            ->setParameter('relationType', Session::DRH)
            ->setParameter('url', $accessUrlId)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * One page of the students and coaches of a course of the session who are in the URL.
     *
     * @param string $sort firstname, lastname, username or status
     *
     * @return list<array{user_id: int, firstname: string, lastname: string, username: string, course_status: int}>
     */
    public function getPageByUrl(
        int $sessionId,
        int $courseId,
        int $accessUrlId,
        string $sort,
        bool $descending,
        int $limit,
        int $offset
    ): array {
        $columns = match ($sort) {
            'firstname' => ['u.firstname', 'u.lastname'],
            'username' => ['u.username'],
            'status' => ['MAX(r.status)', 'u.lastname', 'u.firstname'],
            default => ['u.lastname', 'u.firstname'],
        };
        $qb = $this->createQueryBuilder('r')
            ->select('u.id AS user_id', 'u.firstname', 'u.lastname', 'u.username', 'MAX(r.status) AS course_status')
            ->innerJoin('r.user', 'u')
            ->innerJoin(AccessUrlRelUser::class, 'a', Join::WITH, 'a.user = u')
            ->where('r.session = :session')
            ->andWhere('r.course = :course')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('a.url = :url')
            ->groupBy('u.id, u.firstname, u.lastname, u.username')
            ->setParameter('session', $sessionId)
            ->setParameter('course', $courseId)
            ->setParameter('statuses', [Session::STUDENT, Session::COURSE_COACH])
            ->setParameter('url', $accessUrlId)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
        ;
        foreach ($columns as $column) {
            $qb->addOrderBy($column, $descending ? 'DESC' : 'ASC');
        }

        return array_map(
            static fn (array $row): array => [
                'user_id' => (int) $row['user_id'],
                'firstname' => (string) $row['firstname'],
                'lastname' => (string) $row['lastname'],
                'username' => (string) $row['username'],
                'course_status' => (int) $row['course_status'],
            ],
            $qb->getQuery()->getArrayResult()
        );
    }
}
