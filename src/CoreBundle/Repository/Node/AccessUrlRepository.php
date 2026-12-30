<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourseCategory;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\AccessUrlRelUserGroup;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;

/**
 * @extends ResourceRepository<AccessUrl>
 */
class AccessUrlRepository extends ResourceRepository
{
    /**
     * The association to the related entity, per access URL relation entity.
     */
    private const array URL_RELATION_FIELDS = [
        AccessUrlRelUser::class => 'user',
        AccessUrlRelCourse::class => 'course',
        AccessUrlRelSession::class => 'session',
        AccessUrlRelUserGroup::class => 'userGroup',
        AccessUrlRelCourseCategory::class => 'courseCategory',
    ];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccessUrl::class);
    }

    /**
     * Select the first access_url ID in the list as a default setting for
     * the creation of new users.
     */
    public function getFirstId(): int
    {
        $qb = $this->createQueryBuilder('a');
        $qb->select('MIN (a.id)');

        $q = $qb->getQuery();

        try {
            return (int) $q->getSingleScalarResult();
        } catch (NonUniqueResultException|NoResultException $e) {
            return 0;
        }
    }

    /**
     * @return array<int, AccessUrl>
     */
    public function findByUser(User $user): array
    {
        /** @var QueryBuilder $qb */
        $qb = $this->createQueryBuilder('url');

        return $qb
            ->join('url.users', 'users')
            ->where($qb->expr()->eq('users.user', ':user'))
            ->setParameter('user', $user->getId())
            ->getQuery()
            ->getResult()
        ;
    }

    public function getUserActivePortals(User $user): QueryBuilder
    {
        /** @var QueryBuilder $qb */
        $qb = $this->createQueryBuilder('url');

        return $qb
            ->join('url.users', 'users')
            ->where($qb->expr()->eq('users.user', ':user'))
            ->andWhere($qb->expr()->eq('url.active', true))
            ->andWhere($qb->expr()->neq('url.isLoginOnly', true))
            ->setParameter('user', $user->getId())
        ;
    }

    public function getOnlyLoginAccessUrl(): ?AccessUrl
    {
        return $this->findOneBy(['isLoginOnly' => true]);
    }

    /**
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    public function exists(string $url): bool
    {
        return $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.url = :url')
            ->setParameter('url', $url)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    /**
     * @return array<int, string>
     */
    public function getUrlList(): array
    {
        return $this->createQueryBuilder('a')
            ->select('a.url')
            ->getQuery()
            ->getSingleColumnResult()
        ;
    }

    /**
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    public function isUrlActiveForUser(AccessUrl $url, User $user): bool
    {
        $qb = $this->getOrCreateQueryBuilder(null, 'a');

        $count = $qb
            ->select('COUNT(a.id)')
            ->join('a.users', 'u')
            ->where($qb->expr()->eq('a.id', ':url'))
            ->andWhere($qb->expr()->eq('u.user', ':user'))
            ->andWhere($qb->expr()->eq('a.active', 1))
            ->setParameter('url', $url->getId())
            ->setParameter('user', $user->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    /**
     * @return array<int, AccessUrl>
     */
    public function findAll(string $orientation = 'ASC'): array
    {
        return parent::findBy([], ['url' => $orientation]);
    }

    /**
     * Whether the user is registered in a URL that has no parent (the topmost URL of a tree).
     */
    public function isUserInRootUrl(int $userId): bool
    {
        return null !== $this->getEntityManager()->createQueryBuilder()
            ->select('r.id')
            ->from(AccessUrlRelUser::class, 'r')
            ->innerJoin('r.url', 'a')
            ->where('r.user = :userId')
            ->andWhere('a.parent IS NULL')
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    public function isUserInUrl(int $userId, int $urlId): bool
    {
        return null !== $this->getEntityManager()->createQueryBuilder()
            ->select('r.id')
            ->from(AccessUrlRelUser::class, 'r')
            ->where('r.user = :userId')
            ->andWhere('r.url = :urlId')
            ->setParameter('userId', $userId)
            ->setParameter('urlId', $urlId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * Whether both users are registered in at least one same URL.
     */
    public function usersShareUrl(int $userId, int $otherUserId): bool
    {
        return null !== $this->getEntityManager()->createQueryBuilder()
            ->select('r.id')
            ->from(AccessUrlRelUser::class, 'r')
            ->innerJoin(AccessUrlRelUser::class, 'other', Join::WITH, 'other.url = r.url')
            ->where('r.user = :userId')
            ->andWhere('other.user = :otherUserId')
            ->setParameter('userId', $userId)
            ->setParameter('otherUserId', $otherUserId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * @return int[] every URL id in the subtree of $urlId, $urlId included
     */
    public function findSubtreeIds(int $urlId): array
    {
        return array_map('intval', $this->createSubtreeQueryBuilder()
            ->where('ancestor.id = :urlId')
            ->setParameter('urlId', $urlId)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @return int[] the URL ids the user is registered in, without their descendants
     */
    public function findIdsOfUserUrls(int $userId): array
    {
        return array_map('intval', $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(r.url)')
            ->from(AccessUrlRelUser::class, 'r')
            ->where('r.user = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @return int[] every URL id in the subtrees of the URLs the user is registered in
     */
    public function findSubtreeIdsOfUserUrls(int $userId): array
    {
        return array_map('intval', $this->createSubtreeQueryBuilder()
            ->innerJoin(AccessUrlRelUser::class, 'r', Join::WITH, 'r.url = ancestor')
            ->where('r.user = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Keeps the ids registered in at least one of the URLs, in their original order.
     *
     * @param class-string $relationClass one of the keys of URL_RELATION_FIELDS
     * @param int[]        $ids
     * @param int[]        $urlIds
     *
     * @return int[]
     */
    public function filterIdsInUrls(string $relationClass, array $ids, array $urlIds): array
    {
        $field = self::URL_RELATION_FIELDS[$relationClass]
            ?? throw new InvalidArgumentException(\sprintf('No access URL relation for %s.', $relationClass));

        if ([] === $ids || [] === $urlIds) {
            return [];
        }

        $found = array_map('intval', $this->getEntityManager()->createQueryBuilder()
            ->select("DISTINCT IDENTITY(r.$field)")
            ->from($relationClass, 'r')
            ->where("r.$field IN (:ids)")
            ->andWhere('r.url IN (:urlIds)')
            ->setParameter('ids', $ids)
            ->setParameter('urlIds', $urlIds)
            ->getQuery()
            ->getSingleColumnResult());

        return array_values(array_filter($ids, static fn (int $id): bool => \in_array($id, $found, true)));
    }

    private function createSubtreeQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('descendant')
            ->select('DISTINCT descendant.id')
            ->innerJoin(
                AccessUrl::class,
                'ancestor',
                Join::WITH,
                'IDENTITY(descendant.root) = IDENTITY(ancestor.root)
                    AND descendant.lft >= ancestor.lft
                    AND descendant.rgt <= ancestor.rgt'
            )
        ;
    }
}
