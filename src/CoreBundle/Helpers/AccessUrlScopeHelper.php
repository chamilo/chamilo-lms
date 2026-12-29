<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourseCategory;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\AccessUrlRelUserGroup;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;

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
        private readonly AccessUrlRepository $accessUrlRepository,
    ) {}

    /**
     * Only a ROLE_GLOBAL_ADMIN registered in a root URL spans other URLs. Anyone else, a plain
     * ROLE_ADMIN included, is confined to their own URLs; with a single URL there is nothing to confine.
     */
    public function isUnrestricted(User $user): bool
    {
        $userId = (int) $user->getId();
        if (!isset($this->unrestrictedCache[$userId])) {
            $this->unrestrictedCache[$userId] = $this->accessUrlRepository->isUserInRootUrl($userId)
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
        return $this->managedUrlIdsCache[$userId] = $user->isSuperAdmin()
            ? $this->accessUrlRepository->findSubtreeIdsOfUserUrls($userId)
            : $this->accessUrlRepository->findIdsOfUserUrls($userId);
    }

    private function isSingleUrl(): bool
    {
        return $this->singleUrlCache ??= 1 === $this->accessUrlRepository->count([]);
    }

    public function isUrlManaged(User $user, int $urlId): bool
    {
        $managedUrlIds = $this->getManagedUrlIds($user);

        return null === $managedUrlIds || \in_array($urlId, $managedUrlIds, true);
    }

    public function isUserManaged(User $user, int $targetUserId): bool
    {
        return [] !== $this->filterManagedIds($user, [$targetUserId], AccessUrlRelUser::class);
    }

    public function isCourseManaged(User $user, int $courseId): bool
    {
        return [] !== $this->filterManagedIds($user, [$courseId], AccessUrlRelCourse::class);
    }

    public function isSessionManaged(User $user, int $sessionId): bool
    {
        return [] !== $this->filterManagedIds($user, [$sessionId], AccessUrlRelSession::class);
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
        return $this->filterManagedIds($user, $ids, AccessUrlRelUser::class);
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedCourseIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, AccessUrlRelCourse::class);
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedSessionIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, AccessUrlRelSession::class);
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedUserGroupIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, AccessUrlRelUserGroup::class);
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    public function filterManagedCourseCategoryIds(User $user, array $ids): array
    {
        return $this->filterManagedIds($user, $ids, AccessUrlRelCourseCategory::class);
    }

    /**
     * @param int[]        $ids
     * @param class-string $relationClass
     *
     * @return int[]
     */
    private function filterManagedIds(User $user, array $ids, string $relationClass): array
    {
        $managedUrlIds = $this->getManagedUrlIds($user);
        if (null === $managedUrlIds) {
            return $ids;
        }

        return $this->accessUrlRepository->filterIdsInUrls($relationClass, $ids, $managedUrlIds);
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
     * unrestricted ROLE_GLOBAL_ADMIN (same rule as canManageAccount()).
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

        return $this->accessUrlRepository->usersShareUrl((int) $actor->getId(), (int) $target->getId());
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

        if (!$this->accessUrlRepository->isUserInUrl((int) $user->getId(), $currentUrlId)) {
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
        return $this->accessUrlRepository->findSubtreeIds($urlId);
    }

    /**
     * Whether the roles of the actor let them manage the account of another user, wherever that user is: use
     * canEditUser() too for the URLs. A global administrator is left to the unrestricted global administrators.
     *
     * @param bool $allowSessionAdmin let the session administrators manage the accounts that are not administrators
     */
    public function canManageAccount(User $actor, User $target, bool $allowSessionAdmin = false): bool
    {
        if ($actor->isSuperAdmin()) {
            return !$target->isSuperAdmin()
                || (int) $actor->getId() === (int) $target->getId()
                || $this->isUnrestricted($actor);
        }

        if ($actor->isAdmin()) {
            return !$target->isSuperAdmin();
        }

        return $allowSessionAdmin && $actor->isSessionAdmin() && !$target->isAdmin() && !$target->isSuperAdmin();
    }
}
