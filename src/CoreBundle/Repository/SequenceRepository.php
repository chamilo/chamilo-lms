<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Sequence>
 *
 * The functions inside this class should return an instance of QueryBuilder.
 */
class SequenceRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly CourseRepository $courseRepository,
        private readonly SessionRepository $sessionRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {
        parent::__construct($registry, Sequence::class);
    }

    /**
     * @return array<int, string> titles of the courses, or of the sessions of the current URL, by their id
     */
    public function getItems(int $type): array
    {
        $rows = match ($type) {
            SequenceResource::COURSE_TYPE => $this->courseRepository->getTitles(),
            SequenceResource::SESSION_TYPE => $this->sessionRepository->getTitlesByUrl($this->accessUrlHelper->getCurrentId()),
            default => [],
        };

        return array_map(
            static fn (array $row): string => $row['title'].' ('.$row['id'].')',
            array_column($rows, null, 'id')
        );
    }

    /**
     * @return Course|Session|null
     */
    public function getItem(int $itemId, int $type)
    {
        $resource = null;
        $repo = null;

        switch ($type) {
            case SequenceResource::COURSE_TYPE:
                $repo = $this->getEntityManager()->getRepository(Course::class);

                break;

            case SequenceResource::SESSION_TYPE:
                $repo = $this->getEntityManager()->getRepository(Session::class);

                break;
        }

        if (null !== $repo) {
            $resource = $repo->find($itemId);
        }

        return $resource;
    }

    public function removeSequence(int $id): void
    {
        $sequence = $this->find($id);
        $em = $this->getEntityManager();
        // @todo check delete
        /*$em
            ->createQuery('DELETE FROM Chamilo\CoreBundle\Entity\SequenceResource sr WHERE sr.sequence = :seq')
            ->execute(['seq' => $sequence]);*/

        $em->remove($sequence);
        $em->flush();
    }

    /**
     * @return array
     */
    public function findAllToSelect(string $type)
    {
        $qb = $this->createQueryBuilder('r');
        $qb
            ->leftJoin(SequenceResource::class, 'sr', Join::ON, 'sr.sequence = r')
        ;

        $qb
            ->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->isNull('r.graph'),
                    $qb->expr()->eq('sr.type', $type)
                )
            )
            ->orderBy('r.title')
        ;

        return $qb->getQuery()->getResult();
    }
}
