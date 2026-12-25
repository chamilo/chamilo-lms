<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SessionCategory>
 */
class SessionCategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SessionCategory::class);
    }

    /**
     * @return list<array{id: int, title: string, date_start: string|null, date_end: string|null}> by title
     */
    public function getRowsByUrl(int $accessUrlId, string $keyword = ''): array
    {
        $qb = $this->createQueryBuilder('sc')
            ->select('sc.id AS id', 'sc.title AS title', 'sc.dateStart AS date_start', 'sc.dateEnd AS date_end')
            ->where('sc.url = :url')
            ->setParameter('url', $accessUrlId)
            ->orderBy('sc.title', 'ASC')
        ;
        if ('' !== $keyword) {
            $qb->andWhere('sc.title LIKE :keyword')
                ->setParameter('keyword', '%'.addcslashes($keyword, '%_\\').'%')
            ;
        }

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'title' => $row['title'],
                'date_start' => $row['date_start'] instanceof DateTimeInterface ? $row['date_start']->format('Y-m-d') : null,
                'date_end' => $row['date_end'] instanceof DateTimeInterface ? $row['date_end']->format('Y-m-d') : null,
            ],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * One page of the categories with the number of sessions that each one has in the URL.
     *
     * @param string $sort title, nbr_session, date_start or date_end
     *
     * @return array{total: int, rows: list<array{id: int, title: string, date_start: string|null, date_end: string|null, nbr_session: int}>}
     */
    public function getPageByUrl(
        int $accessUrlId,
        string $keyword,
        string $sort,
        bool $descending,
        int $limit,
        int $offset
    ): array {
        $rows = $this->getRowsByUrl($accessUrlId, trim($keyword));
        $counts = $this->countSessionsByUrl(array_column($rows, 'id'), $accessUrlId);
        $rows = array_map(static fn (array $row): array => $row + ['nbr_session' => $counts[$row['id']] ?? 0], $rows);

        // Sorted here and not in the query: the number of sessions comes from another one.
        $key = \in_array($sort, ['nbr_session', 'date_start', 'date_end'], true) ? $sort : 'title';
        $sign = $descending ? -1 : 1;
        usort($rows, static fn (array $a, array $b): int => $sign * ($a[$key] <=> $b[$key]) ?: $a['id'] <=> $b['id']);

        return ['total' => \count($rows), 'rows' => \array_slice($rows, max(0, $offset), $limit)];
    }

    /**
     * @param list<int> $categoryIds
     *
     * @return array<int, int> by the id of the category
     */
    private function countSessionsByUrl(array $categoryIds, int $accessUrlId): array
    {
        if ([] === $categoryIds) {
            return [];
        }
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(s.category) AS category', 'COUNT(DISTINCT s.id) AS total')
            ->from(Session::class, 's')
            ->innerJoin('s.urls', 'su')
            ->where('su.url = :url')
            ->andWhere('s.category IN (:categories)')
            ->groupBy('s.category')
            ->setParameter('url', $accessUrlId)
            ->setParameter('categories', $categoryIds)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map('intval', array_column($rows, 'total', 'category'));
    }
}
