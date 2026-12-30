<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\AccessUrl;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourseCategory;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\AccessUrlRelUserGroup;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * Puts users, courses, classes and course categories in the access URLs, and takes them out.
 *
 * What to assign is chosen with the class of its relation: AccessUrlRelUser::class for the users, for example. It does
 * not check who asks for it: that is up to the caller (see AccessUrlScopeHelper).
 */
final readonly class AccessUrlAssigner
{
    private const array FIELDS = [
        AccessUrlRelUser::class => 'user',
        AccessUrlRelCourse::class => 'course',
        AccessUrlRelUserGroup::class => 'userGroup',
        AccessUrlRelCourseCategory::class => 'courseCategory',
    ];
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * What does not exist, or already is in the URL, is left as it is.
     *
     * @param class-string $relationClass
     * @param array<int>   $ids
     *
     * @return list<int> those that were not in the URL
     */
    public function add(string $relationClass, array $ids, int $accessUrlId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ([] === $ids || null === $this->entityManager->find(AccessUrl::class, $accessUrlId)) {
            return [];
        }

        $metadata = $this->entityManager->getClassMetadata($relationClass);
        $field = $this->getField($relationClass);
        $ids = $this->filterExisting(
            $metadata->getAssociationTargetClass($field),
            array_values(array_diff($ids, $this->getIds($relationClass, $accessUrlId)))
        );
        $connection = $this->entityManager->getConnection();
        foreach ($ids as $id) {
            $connection->insert($metadata->getTableName(), [
                $metadata->getSingleAssociationJoinColumnName($field) => $id,
                $metadata->getSingleAssociationJoinColumnName('url') => $accessUrlId,
            ]);
        }

        return $ids;
    }

    /**
     * Adds the users, and lets them log in to the URL in the same way as in the others.
     *
     * @param array<int> $userIds
     *
     * @return list<int> those that were not in the URL
     */
    public function addUsersWithLogin(array $userIds, int $accessUrlId): array
    {
        $added = $this->add(AccessUrlRelUser::class, $userIds, $accessUrlId);
        $this->addLogin($userIds, $accessUrlId);

        return $added;
    }

    /**
     * @param class-string $relationClass
     * @param array<int>   $ids
     */
    public function remove(string $relationClass, array $ids, int $accessUrlId): void
    {
        $field = $this->getField($relationClass);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $this->entityManager
                ->createQuery('DELETE FROM '.$relationClass.' r WHERE r.url = :url AND r.'.$field.' IN (:ids)')
                ->setParameter('url', $accessUrlId)
                ->setParameter('ids', $chunk)
                ->execute()
            ;
        }
    }

    /**
     * Leaves only these in the URL.
     *
     * @param class-string $relationClass
     * @param array<int>   $ids
     *
     * @return array{added: list<int>, removed: list<int>}
     */
    public function replace(string $relationClass, array $ids, int $accessUrlId): array
    {
        $removed = array_values(array_diff($this->getIds($relationClass, $accessUrlId), array_map('intval', $ids)));
        $added = $this->add($relationClass, $ids, $accessUrlId);
        $this->remove($relationClass, $removed, $accessUrlId);

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Leaves only these users in the URL, and lets the new ones log in to it.
     *
     * @param array<int> $userIds
     *
     * @return array{added: list<int>, removed: list<int>}
     */
    public function replaceUsersWithLogin(array $userIds, int $accessUrlId): array
    {
        $changes = $this->replace(AccessUrlRelUser::class, $userIds, $accessUrlId);
        $this->addLogin($changes['added'], $accessUrlId);

        return $changes;
    }

    /**
     * Leaves only these course categories in the URL, with all those that are inside them.
     *
     * @param array<int> $categoryIds
     */
    public function replaceCourseCategories(array $categoryIds, int $accessUrlId): void
    {
        $this->replace(AccessUrlRelCourseCategory::class, $this->withDescendants($categoryIds), $accessUrlId);
    }

    /**
     * @param class-string $relationClass
     */
    public function countUrls(string $relationClass, int $id): int
    {
        return $this->entityManager->getRepository($relationClass)->count([$this->getField($relationClass) => $id]);
    }

    /**
     * @param class-string $relationClass
     */
    private function getField(string $relationClass): string
    {
        return self::FIELDS[$relationClass]
            ?? throw new InvalidArgumentException(\sprintf('%s cannot be assigned to an access URL.', $relationClass));
    }

    /**
     * @param class-string $relationClass
     *
     * @return list<int>
     */
    private function getIds(string $relationClass, int $accessUrlId): array
    {
        $ids = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(r.'.$this->getField($relationClass).')')
            ->from($relationClass, 'r')
            ->where('r.url = :url')
            ->setParameter('url', $accessUrlId)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    /**
     * @param class-string $entityClass
     * @param list<int>    $ids
     *
     * @return list<int>
     */
    private function filterExisting(string $entityClass, array $ids): array
    {
        $existing = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($existing, ...$this->entityManager->createQueryBuilder()
                ->select('e.id')
                ->from($entityClass, 'e')
                ->where('e.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getSingleColumnResult());
        }

        return array_values(array_intersect($ids, array_map('intval', $existing)));
    }

    /**
     * The users that have no way to log in to the URL get the first one that they have.
     *
     * @param array<int> $userIds
     */
    private function addLogin(array $userIds, int $accessUrlId): void
    {
        $url = $this->entityManager->find(AccessUrl::class, $accessUrlId);
        if (null === $url) {
            return;
        }

        foreach ($userIds as $userId) {
            $user = $this->entityManager->find(User::class, $userId);
            if (null === $user || !$user->getAuthSourcesByUrl($url)->isEmpty()) {
                continue;
            }
            $source = $user->getAuthSources()->first();
            if ($source) {
                $user->addAuthSourceByAuthentication($source->getAuthentication(), $url);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * @param array<int> $categoryIds
     *
     * @return list<int>
     */
    private function withDescendants(array $categoryIds): array
    {
        $found = [];
        $pending = array_values(array_unique(array_map('intval', $categoryIds)));
        while ([] !== $pending) {
            array_push($found, ...$pending);
            $children = $this->entityManager->createQueryBuilder()
                ->select('c.id')
                ->from(CourseCategory::class, 'c')
                ->where('c.parent IN (:parents)')
                ->setParameter('parents', $pending)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            $pending = array_values(array_diff(array_map('intval', $children), $found));
        }

        return $found;
    }
}
