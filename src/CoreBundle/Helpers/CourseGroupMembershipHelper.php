<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CGroupRelUsergroup;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The members and tutors of the groups of a course, and the class a group can be linked to.
 */
final class CourseGroupMembershipHelper
{
    /**
     * Value of "groups per user" of a category, and of the capacity of a group, that sets no limit.
     */
    public const int NO_LIMIT = 0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function isMember(int $userId, CGroup $group, int $courseId): bool
    {
        return $this->countRelations(CGroupRelUser::class, ['user' => $userId, 'group' => $group->getIid(), 'cId' => $courseId]) > 0;
    }

    public function isTutor(int $userId, CGroup $group): bool
    {
        return $this->countRelations(CGroupRelTutor::class, ['user' => $userId, 'group' => $group->getIid()]) > 0;
    }

    /**
     * @return list<User>
     */
    public function getTutors(CGroup $group): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->innerJoin(CGroupRelTutor::class, 'gt', 'WITH', 'gt.user = u')
            ->where('gt.group = :group')
            ->setParameter('group', $group->getIid())
            ->orderBy('gt.iid', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Titles of the groups each user is a member or a tutor of, in any course.
     *
     * @param array<int> $userIds
     *
     * @return array<int, list<string>> by user id
     */
    public function getGroupTitlesByUser(array $userIds): array
    {
        $titles = [];
        foreach ([CGroupRelUser::class, CGroupRelTutor::class] as $relationClass) {
            $rows = $this->entityManager->createQueryBuilder()
                ->select('IDENTITY(r.user) AS userId', 'g.iid', 'g.title')
                ->from($relationClass, 'r')
                ->innerJoin('r.group', 'g')
                ->where('r.user IN (:users)')
                ->setParameter('users', $userIds)
                ->orderBy('g.iid', 'ASC')
                ->getQuery()
                ->getArrayResult()
            ;
            foreach ($rows as $row) {
                $titles[(int) $row['userId']][(int) $row['iid']] = (string) $row['title'];
            }
        }

        return array_map('array_values', $titles);
    }

    /**
     * Number of groups the user is a member of, in the category or in all of them.
     */
    public function countGroupsOfUser(int $userId, int $categoryId = 0): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.iid)')
            ->from(CGroupRelUser::class, 'r')
            ->innerJoin('r.group', 'g')
            ->where('r.user = :user')
            ->setParameter('user', $userId)
        ;
        if ($categoryId > 0) {
            $qb->andWhere('g.category = :category')->setParameter('category', $categoryId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Number of groups of the category that its busiest user is a member of.
     */
    public function getMaxGroupsOfOneUser(int $categoryId): int
    {
        $counts = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.iid) AS total')
            ->from(CGroupRelUser::class, 'r')
            ->innerJoin('r.group', 'g')
            ->where('g.category = :category')
            ->setParameter('category', $categoryId)
            ->groupBy('r.user')
            ->orderBy('total', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return (int) ($counts[0] ?? 0);
    }

    /**
     * Whether the user can be added to the group: neither a member nor a tutor of it yet and, with $checkLimits,
     * with room left in the group and under the number of groups per user of its category.
     */
    public function canJoin(int $userId, CGroup $group, int $courseId, bool $checkLimits = true): bool
    {
        if ($checkLimits && !$this->hasRoomFor($userId, $group, $courseId)) {
            return false;
        }

        return !$this->isTutor($userId, $group) && !$this->isMember($userId, $group, $courseId);
    }

    public function canSelfRegister(int $userId, CGroup $group, int $courseId): bool
    {
        return $userId > 0
            && $group->getStatus()
            && $group->getSelfRegistrationAllowed()
            && $this->canJoin($userId, $group, $courseId);
    }

    public function canSelfUnregister(int $userId, CGroup $group, int $courseId): bool
    {
        return $userId > 0
            && $group->getStatus()
            && $group->getSelfUnregistrationAllowed()
            && $this->isMember($userId, $group, $courseId);
    }

    /**
     * Adds the users that can still join the group, and skips the others.
     *
     * @param array<int> $userIds
     */
    public function addMembers(array $userIds, CGroup $group, int $courseId): void
    {
        foreach ($this->cleanIds($userIds) as $userId) {
            // One by one: each new member can take the last place.
            if ($this->canJoin($userId, $group, $courseId)) {
                $this->entityManager->getConnection()->insert('c_group_rel_user', [
                    'c_id' => $courseId,
                    'user_id' => $userId,
                    'group_id' => $group->getIid(),
                    'status' => 0,
                    'role' => '',
                ]);
            }
        }
    }

    /**
     * Adds the users as tutors, except those who already are members or tutors of the group.
     *
     * @param array<int> $userIds
     */
    public function addTutors(array $userIds, CGroup $group, int $courseId): void
    {
        foreach ($this->cleanIds($userIds) as $userId) {
            if ($this->canJoin($userId, $group, $courseId, false)) {
                $this->entityManager->getConnection()->insert('c_group_rel_tutor', [
                    'c_id' => $courseId,
                    'user_id' => $userId,
                    'group_id' => $group->getIid(),
                ]);
            }
        }
    }

    /**
     * @param array<int> $userIds
     */
    public function removeMembers(array $userIds, CGroup $group, int $courseId): void
    {
        $userIds = $this->cleanIds($userIds);
        if ([] === $userIds) {
            return;
        }

        $this->entityManager->createQueryBuilder()
            ->delete(CGroupRelUser::class, 'r')
            ->where('r.cId = :course')
            ->andWhere('r.group = :group')
            ->andWhere('r.user IN (:users)')
            ->setParameter('course', $courseId)
            ->setParameter('group', $group->getIid())
            ->setParameter('users', $userIds)
            ->getQuery()
            ->execute()
        ;
    }

    public function removeAllMembers(int $groupId): void
    {
        $this->removeAll(CGroupRelUser::class, $groupId);
    }

    public function removeAllTutors(int $groupId): void
    {
        $this->removeAll(CGroupRelTutor::class, $groupId);
    }

    /**
     * The class whose users are the members of the group, if there is one.
     */
    public function getLinkedClass(CGroup $group): ?Usergroup
    {
        return $this->findClassLink($group)?->getUsergroup();
    }

    /**
     * @return bool false when the group had no linked class
     */
    public function removeClassLink(CGroup $group): bool
    {
        $link = $this->findClassLink($group);
        if (null === $link) {
            return false;
        }

        $this->entityManager->remove($link);
        $this->entityManager->flush();

        return true;
    }

    private function findClassLink(CGroup $group): ?CGroupRelUsergroup
    {
        return $this->entityManager->getRepository(CGroupRelUsergroup::class)->findOneBy(['group' => $group]);
    }

    /**
     * Reads the limits from the database: they can have been changed by a query since the group was loaded.
     */
    private function hasRoomFor(int $userId, CGroup $group, int $courseId): bool
    {
        $limits = $this->entityManager->createQueryBuilder()
            ->select('g.maxStudent', 'c.iid AS categoryId', 'c.groupsPerUser')
            ->from(CGroup::class, 'g')
            ->leftJoin('g.category', 'c')
            ->where('g.iid = :group')
            ->setParameter('group', $group->getIid())
            ->getQuery()
            ->getOneOrNullResult()
        ;
        if (null === $limits) {
            return false;
        }

        $groupsPerUser = (int) $limits['groupsPerUser'];
        if (self::NO_LIMIT !== $groupsPerUser && $this->countGroupsOfUser($userId, (int) $limits['categoryId']) >= $groupsPerUser) {
            return false;
        }

        $maxStudent = (int) $limits['maxStudent'];

        return self::NO_LIMIT === $maxStudent
            || $this->countRelations(CGroupRelUser::class, ['group' => $group->getIid(), 'cId' => $courseId]) < $maxStudent;
    }

    /**
     * @param class-string<CGroupRelTutor|CGroupRelUser> $relationClass
     */
    private function removeAll(string $relationClass, int $groupId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete($relationClass, 'r')
            ->where('r.group = :group')
            ->setParameter('group', $groupId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * @param class-string<CGroupRelTutor|CGroupRelUser> $relationClass
     * @param array<string, int|null>                    $criteria
     */
    private function countRelations(string $relationClass, array $criteria): int
    {
        return $this->entityManager->getRepository($relationClass)->count($criteria);
    }

    /**
     * @param array<int> $userIds
     *
     * @return list<int>
     */
    private function cleanIds(array $userIds): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $userIds))));
    }
}
