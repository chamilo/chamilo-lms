<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\DocumentRecycleBinEntry;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DocumentRecycleBinEntry>
 */
class DocumentRecycleBinEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentRecycleBinEntry::class);
    }

    /**
     * @return list<DocumentRecycleBinEntry>
     */
    public function findOpenForCourse(int $courseId, int $limit = 200): array
    {
        return $this->createQueryBuilder('entry')
            ->andWhere('entry.courseId = :course')
            ->andWhere('entry.restoredAt IS NULL')
            ->setParameter('course', $courseId)
            ->orderBy('entry.deletedAt', 'DESC')
            ->addOrderBy('entry.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Unrestored archives whose root node is one of the given document nodes.
     *
     * @param list<int> $nodeIds
     *
     * @return list<DocumentRecycleBinEntry>
     */
    public function findCovering(array $nodeIds): array
    {
        $nodeIds = array_values(array_filter($nodeIds, static fn (int $id): bool => $id > 0));
        if ([] === $nodeIds) {
            return [];
        }

        return $this->createQueryBuilder('entry')
            ->andWhere('entry.resourceNodeId IN (:nodes)')
            ->andWhere('entry.restoredAt IS NULL')
            ->setParameter('nodes', $nodeIds)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @param list<int> $nodeIds
     *
     * @return list<DocumentRecycleBinEntry>
     */
    public function findOpenByNodes(int $courseId, array $nodeIds): array
    {
        $nodeIds = array_values(array_filter($nodeIds, static fn (int $id): bool => $id > 0));
        if ([] === $nodeIds) {
            return [];
        }

        return $this->createQueryBuilder('entry')
            ->andWhere('entry.courseId = :course')
            ->andWhere('entry.resourceNodeId IN (:nodes)')
            ->andWhere('entry.restoredAt IS NULL')
            ->setParameter('course', $courseId)
            ->setParameter('nodes', $nodeIds)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return list<DocumentRecycleBinEntry>
     */
    public function findExpired(DateTimeImmutable $cutoff, int $afterId, int $limit): array
    {
        return $this->createQueryBuilder('entry')
            ->andWhere('entry.id > :after')
            ->andWhere('COALESCE(entry.restoredAt, entry.deletedAt) <= :cutoff')
            ->setParameter('after', $afterId)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('entry.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;
    }
}
