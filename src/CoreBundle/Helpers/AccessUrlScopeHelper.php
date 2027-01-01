<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Resolves which access URLs a ROLE_GLOBAL_ADMIN may manage, based on which URL(s) they are
 * registered in and the URL tree's parent/child structure.
 *
 * An admin registered in a URL that has no parent (the topmost URL of its tree) is
 * "unrestricted" and manages every URL, exactly like today. An admin registered only in a
 * non-root URL manages that URL and its descendants only. See getManagedUrlIds() for why the
 * unrestricted case is represented as null rather than an id list.
 */
final class AccessUrlScopeHelper
{
    /**
     * @var array<int, bool>
     */
    private array $unrestrictedCache = [];

    /**
     * @var array<int, int[]|null>
     */
    private array $managedUrlIdsCache = [];

    private ?bool $singleUrlCache = null;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * Only a ROLE_GLOBAL_ADMIN registered in a root URL spans other URLs. Anyone else, a plain
     * ROLE_ADMIN included, is confined to their own URLs; with a single URL there is nothing to confine.
     */
    public function isUnrestricted(User $user): bool
    {
        $userId = (int) $user->getId();
        if (!isset($this->unrestrictedCache[$userId])) {
            // fetchOne() returns false (not null) when no row matches.
            $this->unrestrictedCache[$userId] = false !== $this->connection->fetchOne(
                'SELECT 1
                   FROM access_url_rel_user r
                   INNER JOIN access_url a ON a.id = r.access_url_id
                  WHERE r.user_id = :userId
                    AND a.parent_id IS NULL
                  LIMIT 1',
                ['userId' => $userId],
                ['userId' => Types::INTEGER],
            )
                && ($user->isSuperAdmin() || $this->isSingleUrl());
        }

        return $this->unrestrictedCache[$userId];
    }

    /**
     * @return int[]|null null means unrestricted (no filter should be applied); a list means
     *                    exactly these access URL ids are managed
     */
    public function getManagedUrlIds(User $user): ?array
    {
        $userId = (int) $user->getId();
        if (\array_key_exists($userId, $this->managedUrlIdsCache)) {
            return $this->managedUrlIdsCache[$userId];
        }

        if ($this->isUnrestricted($user)) {
            return $this->managedUrlIdsCache[$userId] = null;
        }

        // Only a ROLE_GLOBAL_ADMIN also manages the URLs below their own.
        if (!$user->isSuperAdmin()) {
            return $this->managedUrlIdsCache[$userId] = array_map(
                'intval',
                $this->connection->fetchFirstColumn(
                    'SELECT access_url_id FROM access_url_rel_user WHERE user_id = :userId',
                    ['userId' => $userId],
                    ['userId' => Types::INTEGER],
                ),
            );
        }

        $ids = array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT descendant.id
                   FROM access_url_rel_user r
                   INNER JOIN access_url ancestor
                       ON ancestor.id = r.access_url_id
                   INNER JOIN access_url descendant
                       ON descendant.tree_root = ancestor.tree_root
                      AND descendant.lft >= ancestor.lft
                      AND descendant.rgt <= ancestor.rgt
                  WHERE r.user_id = :userId',
                ['userId' => $userId],
                ['userId' => Types::INTEGER],
            ),
        );

        return $this->managedUrlIdsCache[$userId] = $ids;
    }

    private function isSingleUrl(): bool
    {
        return $this->singleUrlCache ??= 1 === (int) $this->connection->fetchOne('SELECT COUNT(*) FROM access_url');
    }

    public function isUrlManaged(User $user, int $urlId): bool
    {
        $managedUrlIds = $this->getManagedUrlIds($user);

        return null === $managedUrlIds || \in_array($urlId, $managedUrlIds, true);
    }

    public function isUserManaged(User $user, int $targetUserId): bool
    {
        $managedUrlIds = $this->getManagedUrlIds($user);
        if (null === $managedUrlIds) {
            return true;
        }

        // fetchOne() returns false (not null) when no row matches.
        return false !== $this->connection->fetchOne(
            'SELECT 1
               FROM access_url_rel_user
              WHERE user_id = :targetUserId
                AND access_url_id IN (:managedUrlIds)
              LIMIT 1',
            ['targetUserId' => $targetUserId, 'managedUrlIds' => $managedUrlIds],
            ['targetUserId' => Types::INTEGER, 'managedUrlIds' => ArrayParameterType::INTEGER],
        );
    }

    public function isCourseManaged(User $user, int $courseId): bool
    {
        $managedUrlIds = $this->getManagedUrlIds($user);
        if (null === $managedUrlIds) {
            return true;
        }

        // fetchOne() returns false (not null) when no row matches.
        return false !== $this->connection->fetchOne(
            'SELECT 1
               FROM access_url_rel_course
              WHERE c_id = :courseId
                AND access_url_id IN (:managedUrlIds)
              LIMIT 1',
            ['courseId' => $courseId, 'managedUrlIds' => $managedUrlIds],
            ['courseId' => Types::INTEGER, 'managedUrlIds' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Keeps only the ids that are registered on at least one managed URL. An unrestricted actor
     * keeps every id. Used by the assign/bulk endpoints so that an entity of another branch of
     * the hierarchy cannot be pulled into the actor's subtree (which would make it "managed").
     *
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedUserIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, 'access_url_rel_user', 'user_id');
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedCourseIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, 'access_url_rel_course', 'c_id');
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedSessionIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, 'access_url_rel_session', 'session_id');
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedUserGroupIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, 'access_url_rel_usergroup', 'usergroup_id');
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedCourseCategoryIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, 'access_url_rel_course_category', 'course_category_id');
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    private function filterManagedIds(User $user, array $ids, string $table, string $column): array
    {
        $managedUrlIds = $this->getManagedUrlIds($user);
        if (null === $managedUrlIds) {
            return $ids;
        }
        if ([] === $ids || [] === $managedUrlIds) {
            return [];
        }

        // $table and $column are internal constants of this class, never user input.
        $managed = array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                "SELECT DISTINCT $column
                   FROM $table
                  WHERE $column IN (:ids)
                    AND access_url_id IN (:managedUrlIds)",
                ['ids' => $ids, 'managedUrlIds' => $managedUrlIds],
                ['ids' => ArrayParameterType::INTEGER, 'managedUrlIds' => ArrayParameterType::INTEGER],
            )
        );

        return array_values(array_filter($ids, static fn (int $id): bool => \in_array($id, $managed, true)));
    }

    /**
     * A ROLE_GLOBAL_ADMIN may only grant ROLE_GLOBAL_ADMIN to someone else (or to themselves)
     * if they are themselves unrestricted (registered in the topmost URL of a tree).
     */
    public function canGrantGlobalAdminRole(User $actor): bool
    {
        return $actor->hasRole('ROLE_GLOBAL_ADMIN') && $this->isUnrestricted($actor);
    }

    /**
     * An actor may always act on their own account. Acting on another user -- editing OR
     * deleting them, see UserVoter::EDIT / UserVoter::DELETE -- is otherwise confined by
     * the actor's URL scope:
     *
     * - unrestricted (see isUnrestricted()): may act on anyone.
     * - ROLE_GLOBAL_ADMIN scoped to a subtree: may act on any user registered on that URL or
     *   any of its descendants (same rule as isUserManaged()).
     * - any other admin: confined to exactly the URL(s) they are directly registered to --
     *   no descendant expansion, even if one of those URLs itself has children. A plain
     *   admin managing one portal must not be able to reach users of a child portal just
     *   because the URLs happen to share a tree.
     *
     * Regardless of URL scope, another ROLE_GLOBAL_ADMIN may only be acted on by an
     * unrestricted ROLE_GLOBAL_ADMIN (same rule as api_global_admin_can_edit_admin()).
     */
    public function canEditUser(User $actor, User $target): bool
    {
        if ((int) $actor->getId() === (int) $target->getId()) {
            return true;
        }

        if ($target->hasRole('ROLE_GLOBAL_ADMIN')) {
            return $actor->hasRole('ROLE_GLOBAL_ADMIN') && $this->isUnrestricted($actor);
        }

        if ($this->isUnrestricted($actor)) {
            return true;
        }

        if ($actor->hasRole('ROLE_GLOBAL_ADMIN')) {
            return $this->isUserManaged($actor, (int) $target->getId());
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1
               FROM access_url_rel_user actor_reg
               INNER JOIN access_url_rel_user target_reg
                   ON target_reg.access_url_id = actor_reg.access_url_id
              WHERE actor_reg.user_id = :actorId
                AND target_reg.user_id = :targetId
              LIMIT 1',
            ['actorId' => (int) $actor->getId(), 'targetId' => (int) $target->getId()],
            ['actorId' => Types::INTEGER, 'targetId' => Types::INTEGER],
        );
    }

    /**
     * Access URLs whose users a report opened from the portal $currentUrlId may put side by side.
     *
     * Always the current portal. In addition, a ROLE_GLOBAL_ADMIN who is registered in the current portal (so the
     * current portal is the parent of the subtree they manage) also gets the descendants of that portal, restricted
     * to the URLs they manage. From any other portal, or for any other role, it is the current portal alone.
     *
     * @return int[]
     */
    public function getReportUrlIds(User $user, int $currentUrlId): array
    {
        if (!$user->hasRole('ROLE_GLOBAL_ADMIN')) {
            return [$currentUrlId];
        }

        // fetchOne() returns false (not null) when no row matches.
        $registered = false !== $this->connection->fetchOne(
            'SELECT 1 FROM access_url_rel_user WHERE user_id = :userId AND access_url_id = :urlId LIMIT 1',
            ['userId' => (int) $user->getId(), 'urlId' => $currentUrlId],
            ['userId' => Types::INTEGER, 'urlId' => Types::INTEGER],
        );
        if (!$registered) {
            return [$currentUrlId];
        }

        $ids = $this->getDescendantUrlIds($currentUrlId);
        $managed = $this->getManagedUrlIds($user);
        if (null !== $managed) {
            $ids = array_values(array_intersect($ids, $managed));
        }

        return array_values(array_unique([$currentUrlId, ...$ids]));
    }

    /**
     * @return int[] every access URL id in the subtree rooted at $urlId (including $urlId itself)
     */
    public function getDescendantUrlIds(int $urlId): array
    {
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT descendant.id
                   FROM access_url ancestor
                   INNER JOIN access_url descendant
                       ON descendant.tree_root = ancestor.tree_root
                      AND descendant.lft >= ancestor.lft
                      AND descendant.rgt <= ancestor.rgt
                  WHERE ancestor.id = :urlId',
                ['urlId' => $urlId],
                ['urlId' => Types::INTEGER],
            ),
        );
    }
}
