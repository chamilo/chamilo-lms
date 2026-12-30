<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CGroup;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CGroup>
 */
final class CGroupRepository extends ResourceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CGroup::class);
    }

    /**
     * @param int|null $categoryId null for the groups of every category and those without category
     */
    public function findAllByCourse(
        Course $course,
        ?Session $session = null,
        ?string $title = null,
        ?int $status = null,
        ?int $categoryId = null
    ): QueryBuilder {
        $qb = $this->getResourcesByCourse($course, $session);

        $this->addStatusQueryBuilder($status, $qb);
        $this->addCategoryQueryBuilder($categoryId, $qb);
        $this->addTitleQueryBuilder($title, $qb);

        return $qb;
    }

    /**
     * The group with this id, only when it belongs to the given course.
     */
    public function findOneInCourse(int $groupId, Course $course): ?CGroup
    {
        $group = $this->find($groupId);

        return $group instanceof CGroup && $group->isDirectChildOfCourse($course) ? $group : null;
    }

    public function findOneByTitle(string $name): ?CGroup
    {
        return $this->findOneBy(
            [
                'title' => $name,
            ]
        );
    }

    private function addStatusQueryBuilder(?int $status = null, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        if (null !== $status) {
            $qb
                ->andWhere('resource.status = :status')
                ->setParameter('status', $status)
            ;
        }

        return $qb;
    }

    private function addCategoryQueryBuilder(?int $categoryId = null, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        if (null !== $categoryId) {
            $qb
                ->andWhere('resource.category = :category')
                ->setParameter('category', $categoryId)
            ;
        }

        return $qb;
    }
}
