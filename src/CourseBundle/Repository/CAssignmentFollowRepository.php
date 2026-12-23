<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentFollow;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CAssignmentFollow>
 */
class CAssignmentFollowRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CAssignmentFollow::class);
    }

    public function isFollowing(CAssignment $publication, User $user): bool
    {
        return null !== $this->findOneBy([
            'publication' => (int) $publication->getIid(),
            'user' => (int) $user->getId(),
        ]);
    }

    /**
     * Idempotent: following an assignment twice keeps a single row.
     */
    public function follow(CAssignment $publication, User $user): void
    {
        if ($this->isFollowing($publication, $user)) {
            return;
        }

        $em = $this->getEntityManager();
        $em->persist(new CAssignmentFollow($publication, $user));
        $em->flush();
    }

    public function unfollow(CAssignment $publication, User $user): void
    {
        $this->createQueryBuilder('f')
            ->delete()
            ->where('f.publication = :publication')
            ->andWhere('f.user = :user')
            ->setParameter('publication', (int) $publication->getIid())
            ->setParameter('user', (int) $user->getId())
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * @return list<User>
     */
    public function findFollowers(CAssignment $publication): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->innerJoin(CAssignmentFollow::class, 'f', Join::ON, 'f.user = u')
            ->where('f.publication = :publication')
            ->setParameter('publication', (int) $publication->getIid())
            ->orderBy('f.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }
}
