<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Exception;

/**
 * @extends ResourceRepository<Usergroup>
 */
class UsergroupRepository extends ResourceRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {
        parent::__construct($registry, Usergroup::class);
    }

    public function findBySession(Session $session, bool $checkAccessUrl = false): array
    {
        $qb = $this->createQueryBuilder('ug')
            ->innerJoin('ug.sessions', 'ugs')
            ->where('ugs.session = :session')
            ->setParameter('session', (int) $session->getId())
        ;

        if ($checkAccessUrl && $this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();
            $qb->innerJoin('ug.urls', 'url')
                ->andWhere('url.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        return $qb->getQuery()->getResult();
    }

    public function findByCourse(Course $course, bool $checkAccessUrl = false): array
    {
        $qb = $this->createQueryBuilder('ug')
            ->innerJoin('ug.courses', 'ugc')
            ->where('ugc.course = :course')
            ->setParameter('course', (int) $course->getId())
        ;

        if ($checkAccessUrl && $this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('ug.urls', 'url')
                ->andWhere('url.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        return $qb->getQuery()->getResult();
    }

    public function getGroupsByUser(int $userId, array|int $relationType = 0, bool $withImage = false): array
    {
        $qb = $this->createQueryBuilder('g')
            ->innerJoin('g.users', 'gu')
            ->where('gu.user = :userId')
            ->setParameter('userId', $userId)
            ->andWhere('g.groupType = :socialClass')
            ->setParameter('socialClass', Usergroup::SOCIAL_CLASS)
        ;

        if (0 !== $relationType) {
            if (\is_array($relationType)) {
                $qb->andWhere('gu.relationType IN (:relationType)')
                    ->setParameter('relationType', $relationType)
                ;
            } else {
                $qb->andWhere('gu.relationType = :relationType')
                    ->setParameter('relationType', $relationType)
                ;
            }
        }

        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('g.urls', 'u')
                ->andWhere('u.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        $qb->orderBy('g.createdAt', 'DESC');
        $query = $qb->getQuery();

        return $query->getResult();
    }

    public function countMembers(int $usergroupId): int
    {
        $qb = $this->createQueryBuilder('g')
            ->select('count(gu.id)')
            ->innerJoin('g.users', 'gu')
            ->where('g.id = :usergroupId')
            ->setParameter('usergroupId', $usergroupId)
        ;

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Member counts of several classes at once, keyed by class id. Counts the same members as
     * UserGroupModel::getUserGroupUsers() and findMembersPage(): on a multi-URL portal, only the
     * members registered in the current URL.
     *
     * @param list<int> $usergroupIds
     *
     * @return array<int, int>
     */
    public function countMembersByUsergroups(array $usergroupIds): array
    {
        if ([] === $usergroupIds) {
            return [];
        }

        $qb = $this->membersQueryBuilder()
            ->select('IDENTITY(ru.usergroup) AS usergroupId, COUNT(ru.id) AS members')
            ->andWhere('ru.usergroup IN (:usergroupIds)')
            ->setParameter('usergroupIds', $usergroupIds)
            ->groupBy('ru.usergroup')
        ;

        $counts = array_fill_keys($usergroupIds, 0);
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(int) $row['usergroupId']] = (int) $row['members'];
        }

        return $counts;
    }

    /**
     * One page of a class' members, ordered by last name, first name. Only the fields the class
     * lists already show (name and username) are returned.
     *
     * @return list<array{id: int, firstname: string, lastname: string, username: string}>
     */
    public function findMembersPage(int $usergroupId, int $offset, int $limit): array
    {
        $rows = $this->membersQueryBuilder()
            ->select('u.id', 'u.firstname', 'u.lastname', 'u.username')
            ->andWhere('ru.usergroup = :usergroupId')
            ->setParameter('usergroupId', $usergroupId, Types::INTEGER)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'firstname' => (string) ($row['firstname'] ?? ''),
                'lastname' => (string) ($row['lastname'] ?? ''),
                'username' => (string) ($row['username'] ?? ''),
            ],
            $rows
        );
    }

    private function membersQueryBuilder(): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->from(UsergroupRelUser::class, 'ru')
            ->innerJoin('ru.user', 'u')
        ;

        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();
            if (null === $accessUrl) {
                return $qb->andWhere('u.id = 0');
            }

            $qb->innerJoin(AccessUrlRelUser::class, 'urlUser', 'WITH', 'urlUser.user = u AND urlUser.url = :accessUrlId')
                ->setParameter('accessUrlId', $accessUrl->getId(), Types::INTEGER)
            ;
        }

        return $qb;
    }

    public function getNewestGroups(int $limit = 30, string $query = ''): array
    {
        $qb = $this->createQueryBuilder('g')
            ->select('g')
            ->where('g.groupType = :socialClass')
            ->setParameter('socialClass', Usergroup::SOCIAL_CLASS)
            ->andWhere('EXISTS (SELECT 1 FROM '.UsergroupRelUser::class.' gu WHERE gu.usergroup = g)')
            ->orderBy('g.createdAt', 'DESC')
            ->setMaxResults($limit)
        ;

        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('g.urls', 'u')
                ->andWhere('u.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        if (!empty($query)) {
            $qb->andWhere('g.title LIKE :query OR g.description LIKE :query')
                ->setParameter('query', '%'.$query.'%')
            ;
        }

        return $qb->getQuery()->getResult();
    }

    public function getPopularGroups(int $limit = 30): array
    {
        $qb = $this->createQueryBuilder('g')
            ->select('g, (SELECT COUNT(gc) FROM '.UsergroupRelUser::class.' gc WHERE gc.usergroup = g AND gc.relationType IN (:relationTypes)) AS HIDDEN memberCount')
            ->where('g.groupType = :socialClass')
            ->setParameter('socialClass', Usergroup::SOCIAL_CLASS)
            ->andWhere('EXISTS (SELECT 1 FROM '.UsergroupRelUser::class.' gu WHERE gu.usergroup = g AND gu.relationType IN (:relationTypes))')
            ->setParameter('relationTypes', [
                Usergroup::GROUP_USER_PERMISSION_ADMIN,
                Usergroup::GROUP_USER_PERMISSION_READER,
                Usergroup::GROUP_USER_PERMISSION_HRM,
            ])
            ->orderBy('memberCount', 'DESC')
            ->setMaxResults($limit)
        ;

        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('g.urls', 'u')
                ->andWhere('u.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        return $qb->getQuery()->getResult();
    }

    public function findGroupById($id)
    {
        $qb = $this->createQueryBuilder('ug')
            ->where('ug.id = :id')
            ->setParameter('id', $id)
        ;

        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('ug.urls', 'u')
                ->andWhere('u.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    public function searchGroups(string $searchTerm, int $limit = 50): array
    {
        $qb = $this->createQueryBuilder('g')
            ->where('g.groupType = :socialClass')
            ->setParameter('socialClass', Usergroup::SOCIAL_CLASS)
            ->andWhere('g.title LIKE :searchTerm')
            ->setParameter('searchTerm', '%'.$searchTerm.'%')
            ->setMaxResults($limit)
        ;

        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('g.urls', 'u')
                ->andWhere('u.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param int|null $limit the page size, null returns all the users
     */
    public function getUsersByGroup(
        int $groupID,
        bool $includeNormalClass = false,
        int $offset = 0,
        ?int $limit = null,
    ): array {
        $results = $this->createUsersByGroupQueryBuilder($groupID, $includeNormalClass)
            ->select('u.id, u.username, u.email, gu.relationType, u.pictureUri, u.firstname, u.lastname')
            ->orderBy('u.username', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;

        $userRepository = $this->getEntityManager()->getRepository(User::class);

        foreach ($results as &$user) {
            $user['pictureUri'] = $userRepository->getUserPicture($user['id']);
        }

        return $results;
    }

    /**
     * Counts the users that getUsersByGroup() lists: countMembers() also counts the pending invitations.
     */
    public function countUsersByGroup(int $groupID): int
    {
        return (int) $this->createUsersByGroupQueryBuilder($groupID)
            ->select('COUNT(gu.id)')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    public function addUserToGroup(int $userId, int $groupId, int $relationType = Usergroup::GROUP_USER_PERMISSION_READER): void
    {
        $group = $this->find($groupId);
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);

        if (!$group || !$user) {
            throw new Exception('Group or User not found');
        }

        // Adding a plain member to a closed group only invites them.
        if (Usergroup::GROUP_USER_PERMISSION_READER === $relationType
            && Usergroup::GROUP_PERMISSION_CLOSED === (int) $group->getVisibility()
        ) {
            $relationType = Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION;
        }

        $existingRelation = $this->getEntityManager()->getRepository(UsergroupRelUser::class)->findOneBy([
            'usergroup' => $group,
            'user' => $user,
        ]);

        if (!$existingRelation) {
            $existingRelation = new UsergroupRelUser();
            $existingRelation->setUsergroup($group);
            $existingRelation->setUser($user);
        }

        $existingRelation->setRelationType($relationType);

        $this->getEntityManager()->persist($existingRelation);
        $this->getEntityManager()->flush();
    }

    public function updateUserRole($userId, $groupId, $relationType = Usergroup::GROUP_USER_PERMISSION_READER): void
    {
        $qb = $this->createQueryBuilder('g');
        $qb->delete(UsergroupRelUser::class, 'gu')
            ->where('gu.usergroup = :groupId')
            ->andWhere('gu.user = :userId')
            ->setParameter('groupId', $groupId)
            ->setParameter('userId', $userId)
        ;

        $query = $qb->getQuery();
        $query->execute();

        $group = $this->find($groupId);
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);

        if (!$group || !$user) {
            throw new Exception('Group or User not found');
        }

        $usergroupRelUser = new UsergroupRelUser();
        $usergroupRelUser->setUsergroup($group);
        $usergroupRelUser->setUser($user);
        $usergroupRelUser->setRelationType($relationType);

        $this->getEntityManager()->persist($usergroupRelUser);
        $this->getEntityManager()->flush();
    }

    public function removeUserFromGroup(int $userId, int $groupId, bool $checkLeaveRestriction = true): bool
    {
        /** @var Usergroup|null $group */
        $group = $this->find($groupId);
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);

        if (!$group || !$user) {
            throw new Exception('Group or User not found');
        }

        if ($checkLeaveRestriction && !$group->getAllowMembersToLeaveGroup()) {
            throw new Exception('Members are not allowed to leave this group');
        }

        $relation = $this->getEntityManager()->getRepository(UsergroupRelUser::class)->findOneBy([
            'usergroup' => $group,
            'user' => $user,
        ]);

        if ($relation) {
            $this->getEntityManager()->remove($relation);
            $this->getEntityManager()->flush();

            return true;
        }

        return false;
    }

    public function getInvitedUsersByGroup(int $groupID)
    {
        $qb = $this->createQueryBuilder('g')
            ->innerJoin('g.users', 'gu')
            ->innerJoin('gu.user', 'u')
            ->where('g.id = :groupID')
            ->setParameter('groupID', $groupID)
            ->andWhere('gu.relationType = :relationType')
            ->setParameter('relationType', Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION)
            ->select('u.id, u.username, u.email, gu.relationType')
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * @return User[]
     */
    public function getInvitedUsers(int $groupId): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->from(User::class, 'u')
            ->innerJoin(UsergroupRelUser::class, 'rel', Join::WITH, 'rel.user = u')
            ->where('rel.usergroup = :groupId')
            ->andWhere('rel.relationType = :relationType')
            ->setParameter('groupId', $groupId)
            ->setParameter('relationType', Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION)
            ->select('u')
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * The users who asked to join a group and wait for a moderator.
     *
     * @return User[]
     */
    public function getUsersWaitingToJoin(int $groupId): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->innerJoin(UsergroupRelUser::class, 'rel', Join::WITH, 'rel.user = u')
            ->where('rel.usergroup = :groupId')
            ->andWhere('rel.relationType = :relationType')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('groupId', $groupId)
            ->setParameter('relationType', Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER)
            ->setParameter('softDeleted', User::SOFT_DELETED)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    public function searchGroupsByTags(string $tag, int $from = 0, int $number_of_items = 10, bool $getCount = false)
    {
        $qb = $this->createQueryBuilder('g');

        if ($getCount) {
            $qb->select('COUNT(g.id)');
        } else {
            $qb->select('g.id, g.title, g.description, g.url, g.picture');
        }

        $qb->where('g.groupType = :socialClass')
            ->setParameter('socialClass', Usergroup::SOCIAL_CLASS)
            ->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->like('g.title', ':tag'),
                    $qb->expr()->like('g.description', ':tag'),
                    $qb->expr()->like('g.url', ':tag')
                )
            )
            ->setParameter('tag', '%'.$tag.'%')
        ;

        // After the where() above, which would otherwise drop the portal condition.
        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrl = $this->accessUrlHelper->getCurrent();

            $qb->innerJoin('g.urls', 'u')
                ->andWhere('u.url = :urlId')
                ->setParameter('urlId', $accessUrl->getId())
            ;
        }

        if (!$getCount) {
            $qb->orderBy('g.title', 'ASC')
                ->setFirstResult($from)
                ->setMaxResults($number_of_items)
            ;
        }

        return $getCount ? $qb->getQuery()->getSingleScalarResult() : $qb->getQuery()->getResult();
    }

    public function getUsergroupPicture(int $userGroupId, int $size = 128): string
    {
        $usergroup = $this->find($userGroupId);
        if (!$usergroup instanceof Usergroup) {
            return '/img/icons/64/group_na.png';
        }

        if (!$this->illustrationRepository->hasIllustration($usergroup)) {
            return $usergroup->getDefaultIllustration(64);
        }

        $url = $this->illustrationRepository->getIllustrationUrl($usergroup);
        $params = [
            'w' => max(64, $size),
            'rand' => uniqid('ug_', true),
        ];
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($params);
    }

    public function isGroupMember(int $groupId, User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $userRole = $this->getUserGroupRole($groupId, $user->getId());

        $allowedRoles = [
            Usergroup::GROUP_USER_PERMISSION_ADMIN,
            Usergroup::GROUP_USER_PERMISSION_MODERATOR,
            Usergroup::GROUP_USER_PERMISSION_READER,
            Usergroup::GROUP_USER_PERMISSION_HRM,
        ];

        return \in_array($userRole, $allowedRoles, true);
    }

    public function getUserGroupRole(int $groupId, int $userId): ?int
    {
        $qb = $this->createQueryBuilder('g');
        $qb->innerJoin('g.users', 'gu')
            ->where('g.id = :groupId AND gu.user = :userId')
            ->setParameter('groupId', $groupId)
            ->setParameter('userId', $userId)
            ->orderBy('gu.id', 'DESC')
            ->select('gu.relationType')
            ->setMaxResults(1)
        ;

        $result = $qb->getQuery()->getOneOrNullResult();

        return $result ? $result['relationType'] : null;
    }

    /**
     * The roles of a user in all the groups where he has one, by group id.
     *
     * @return array<int, int>
     */
    public function getUserRoles(int $userId): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(ru.usergroup) AS groupId', 'ru.relationType')
            ->from(UsergroupRelUser::class, 'ru')
            ->where('ru.user = :userId')
            ->orderBy('ru.id', 'ASC')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map('intval', array_column($rows, 'relationType', 'groupId'));
    }

    /**
     * Same roles as isGroupMember(), but without its super-admin bypass: this checks whether
     * ANOTHER user (e.g. a message receiver) genuinely belongs to the group, where that bypass
     * would wrongly treat a non-member super-admin as a member.
     */
    public function isActualGroupMember(int $groupId, int $userId): bool
    {
        $userRole = $this->getUserGroupRole($groupId, $userId);

        return \in_array($userRole, [
            Usergroup::GROUP_USER_PERMISSION_ADMIN,
            Usergroup::GROUP_USER_PERMISSION_MODERATOR,
            Usergroup::GROUP_USER_PERMISSION_READER,
            Usergroup::GROUP_USER_PERMISSION_HRM,
        ], true);
    }

    /**
     * Whether the group belongs to the current access URL, same join as findBySession()/
     * findByCourse() above. On a single-URL platform every group is reachable, matching those
     * methods' own guard.
     */
    public function isGroupInCurrentAccessUrl(int $groupId): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $accessUrl = $this->accessUrlHelper->getCurrent();

        $qb = $this->createQueryBuilder('g')
            ->innerJoin('g.urls', 'u')
            ->where('g.id = :groupId')
            ->andWhere('u.url = :urlId')
            ->setParameter('groupId', $groupId)
            ->setParameter('urlId', $accessUrl?->getId())
        ;

        return null !== $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Ids of the classes and social groups the user belongs to, without the pending invitations and requests.
     *
     * @return int[]
     */
    public function getMemberGroupIds(int $userId): array
    {
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(gu.usergroup)')
            ->from(UsergroupRelUser::class, 'gu')
            ->where('gu.user = :userId')
            ->andWhere('gu.relationType NOT IN (:notMemberTypes)')
            ->setParameter('userId', $userId)
            ->setParameter('notMemberTypes', [
                Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION,
                Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
                Usergroup::GROUP_USER_PERMISSION_ANONYMOUS,
            ])
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    /**
     * Ids of the confirmed friends (friends and good friends) of a user: not pending requests,
     * deleted relations, HR managers or bosses.
     *
     * @return int[]
     */
    public function getConfirmedFriendIds(int $userId): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(r.friend) AS friendId')
            ->from(UserRelUser::class, 'r')
            ->where('r.user = :userId')
            ->andWhere('r.relationType IN (:types)')
            ->setParameter('userId', $userId)
            ->setParameter('types', [UserRelUser::USER_RELATION_TYPE_FRIEND, UserRelUser::USER_RELATION_TYPE_GOODFRIEND])
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(static fn (array $row): int => (int) $row['friendId'], $rows);
    }

    public function isGroupModerator(int $groupId, int $userId): bool
    {
        $relationType = $this->getUserGroupRole($groupId, $userId);

        return \in_array($relationType, [
            Usergroup::GROUP_USER_PERMISSION_ADMIN,
            Usergroup::GROUP_USER_PERMISSION_MODERATOR,
        ]);
    }

    /**
     * Determines whether to use the multi-URL feature.
     *
     * @return bool true if multi-URLs should be used, false otherwise
     */
    public function getUseMultipleUrl(): bool
    {
        // TODO: Implement the actual logic to determine if multi-URLs should be used.
        // For now, returning false as a default value.
        return false;
    }

    /**
     * Gets the current access URL ID.
     *
     * @return int the ID of the current access URL
     */
    public function getCurrentAccessUrlId(): int
    {
        // TODO: Implement the actual logic to obtain the current access URL ID.
        // For now, returning 1 as a default value.
        return 1;
    }

    public function getOneByTitleInUrl(string $title, AccessUrl $url): ?Usergroup
    {
        $qb = $this->getOrCreateQueryBuilder(null, 'g');

        return $qb
            ->innerJoin('g.urls', 'u')
            ->where($qb->expr()->eq('g.title', ':title'))
            ->andWhere($qb->expr()->eq('u.url', ':url'))
            ->setMaxResults(1)
            ->setParameter('title', $title)
            ->setParameter('url', $url->getId())
            ->setParameter('title', $title)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    private function createUsersByGroupQueryBuilder(int $groupID, bool $includeNormalClass = false): QueryBuilder
    {
        $relationTypes = [
            Usergroup::GROUP_USER_PERMISSION_ADMIN,
            Usergroup::GROUP_USER_PERMISSION_READER,
            Usergroup::GROUP_USER_PERMISSION_MODERATOR,
            Usergroup::GROUP_USER_PERMISSION_HRM,
        ];

        if ($includeNormalClass) {
            $relationTypes[] = 0;
        }

        return $this->createQueryBuilder('g')
            ->innerJoin('g.users', 'gu')
            ->innerJoin('gu.user', 'u')
            ->where('g.id = :groupID')
            ->andWhere('gu.relationType IN (:relationTypes)')
            ->setParameter('groupID', $groupID)
            ->setParameter('relationTypes', $relationTypes)
        ;
    }
}
