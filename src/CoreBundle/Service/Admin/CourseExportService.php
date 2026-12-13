<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Generator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class CourseExportService
{
    public const array COLUMNS = ['Code', 'Title', 'CourseCategory', 'CourseCategoryName', 'Teacher', 'Language', 'Users', 'OtherTeachers'];

    public function __construct(
        private EntityManagerInterface $em,
        private CourseCategoryRepository $categories,
    ) {}

    /**
     * @return list<array{id: int, label: string}>
     */
    public function options(int $portalId): array
    {
        $rows = $this->courses($portalId)->select('c.id', 'c.code', 'c.title')
            ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'label' => $row['title'].' ('.$row['code'].')',
        ], $rows);
    }

    /**
     * A null selection exports all scoped courses; an empty explicit selection is invalid.
     * The legacy CSV importer accepts exactly one category and a pipe-separated list of teacher usernames.
     *
     * @param list<int>|null $selected
     *
     * @return Generator<int, list<string>>
     */
    public function rows(int $portalId, bool $multipleUrls, bool $allowBaseCategories, ?array $selected): Generator
    {
        $qb = $this->courses($portalId)
            ->select('c.id', 'c.code', 'c.title', 'l.isocode AS language')
            ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')
        ;
        if (null !== $selected) {
            if ([] === $selected) {
                throw new BadRequestHttpException('There are no selected courses or the courses list is empty.');
            }
            $qb->andWhere('c.id IN (:selected)')->setParameter('selected', $selected);
        }
        $courses = $qb->getQuery()->getArrayResult();
        // Reject the entire selection if a requested course is missing, deleted or outside the portal.
        if (null !== $selected && \count($courses) !== \count(array_unique($selected))) {
            throw new NotFoundHttpException('Course not found.');
        }
        if ([] === $courses) {
            throw new BadRequestHttpException('There are no selected courses or the courses list is empty.');
        }

        $categoryIds = $this->categories->findIdsInAccessUrlTree($allowBaseCategories ? [$portalId, 1] : [$portalId]);
        // Batch the two to-many relations independently to avoid a Cartesian product and N+1 queries.
        foreach (array_chunk($courses, 500) as $batch) {
            $ids = array_map(static fn (array $course): int => (int) $course['id'], $batch);
            $categories = $this->categoryRows($portalId, $ids, $categoryIds);
            $members = $this->memberRows($portalId, $multipleUrls, $ids);
            foreach ($batch as $course) {
                $id = (int) $course['id'];
                $category = $categories[$id] ?? ['code' => '', 'title' => ''];
                $teachers = implode('|', array_unique($members[$id]['teachers'] ?? []));
                $students = implode('|', array_unique($members[$id]['students'] ?? []));

                yield [
                    $course['code'], $course['title'], $category['code'], $category['title'],
                    $teachers, $course['language'], $students, $teachers,
                ];
            }
        }
    }

    private function courses(int $portalId): QueryBuilder
    {
        return $this->em->createQueryBuilder()->from(Course::class, 'c')
            ->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
            ->innerJoin('c.courseLanguageEntity', 'l')
            ->andWhere('c.deletedAt IS NULL')->setParameter('portal', $portalId)
            ->distinct()
        ;
    }

    /**
     * @param list<int> $ids
     * @param list<int> $categoryIds
     *
     * @return array<int, array{code: string, title: string}>
     */
    private function categoryRows(int $portalId, array $ids, array $categoryIds): array
    {
        if ([] === $categoryIds) {
            return [];
        }
        $rows = $this->courses($portalId)->select('c.id AS courseId', 'cat.id AS categoryId', 'cat.code', 'cat.title')
            ->innerJoin('c.categories', 'cat')
            ->andWhere('c.id IN (:ids) AND cat.id IN (:categories)')
            ->setParameter('ids', $ids)->setParameter('categories', $categoryIds)
            ->orderBy('c.id', 'ASC')->addOrderBy('cat.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;
        $result = [];
        foreach ($rows as $row) {
            // Pick a deterministic visible category, not an invented primary category.
            $result[(int) $row['courseId']] ??= ['code' => $row['code'], 'title' => $row['title']];
        }

        return $result;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, list<string>>>
     */
    private function memberRows(int $portalId, bool $multipleUrls, array $ids): array
    {
        $qb = $this->courses($portalId)->select('c.id AS courseId', 'u.username', 'r.status')
            ->innerJoin('c.users', 'r')->innerJoin('r.user', 'u')
            ->andWhere('c.id IN (:ids) AND r.relationType <> :hr AND u.active <> :deleted')
            ->andWhere('u.status NOT IN (:systemStatuses)')
            ->setParameter('ids', $ids)->setParameter('hr', 1)->setParameter('deleted', User::SOFT_DELETED)
            ->setParameter('systemStatuses', [User::ANONYMOUS, User::ROLE_FALLBACK])
            ->orderBy('c.id', 'ASC')->addOrderBy('u.username', 'ASC')
        ;
        if ($multipleUrls) {
            $qb->innerJoin('u.portals', 'up')->andWhere('up.url = :portal');
        }
        $result = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $group = CourseRelUser::TEACHER === (int) $row['status'] ? 'teachers' : 'students';
            $result[(int) $row['courseId']][$group][] = $row['username'];
        }

        return $result;
    }
}
