<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Doctrine\Orm\Extension\FilterExtension;
use ApiPlatform\Doctrine\Orm\Extension\OrderExtension;
use ApiPlatform\Doctrine\Orm\Extension\PaginationExtension;
use ApiPlatform\Doctrine\Orm\Extension\QueryResultCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * State provider for GET /api/users (collection).
 *
 * - Admins, teachers and session managers receive the full "user:read" group
 *   and no extra visibility filter: they can list all platform users.
 *
 * - Every other authenticated role receives only "user:read:public" (id,
 *   username, firstname, lastname, illustrationUrl) and the result set is
 *   restricted to users they are already related to via UserRelUser (friends,
 *   boss/HRM relationships, etc.) plus themselves.
 *
 * All registered API Platform query filters (search, order, pagination) still
 * apply on top of the visibility constraint.
 *
 * @template-implements ProviderInterface<User>
 */
final class UserCollectionStateProvider implements ProviderInterface
{
    private array $extensions;

    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.collection_provider')]
        private readonly ProviderInterface $collectionProvider,
        #[Autowire(service: 'api_platform.doctrine.orm.state.item_provider')]
        private readonly ProviderInterface $itemProvider,
        private readonly UserRepository $userRepository,
        private readonly UserHelper $userHelper,
        private readonly Security $security,
        FilterExtension $filterExtension,
        OrderExtension $orderExtension,
        PaginationExtension $paginationExtension,
    ) {
        $this->extensions = [$filterExtension, $orderExtension, $paginationExtension];
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|object|null
    {
        if (!$operation instanceof GetCollection) {
            return $this->itemProvider->provide($operation, $uriVariables, $context);
        }

        $currentUser = $this->userHelper->getCurrent();

        // Admins: delegate entirely to the default provider with full groups and filters —
        // UserSerializerContextBuilder::isPrivileged() grants them the full "user:read" group too.
        if (
            $this->security->isGranted('ROLE_ADMIN')
            || $this->security->isGranted('ROLE_SUPER_ADMIN')
            || $this->security->isGranted('ROLE_GLOBAL_ADMIN')
        ) {
            return $this->collectionProvider->provide($operation, $uriVariables, $context);
        }

        // Teachers and session managers may list every platform user (no row restriction), but
        // UserSerializerContextBuilder does NOT grant them "user:read" — they only ever see
        // "user:read:public" (no e-mail). The ?email= search filter would otherwise still work
        // as an existence oracle even though the value never appears in the response, so it is
        // dropped here before FilterExtension reads it, the same as for unprivileged users below.
        if ($this->security->isGranted('ROLE_TEACHER') || $this->security->isGranted('ROLE_SESSION_MANAGER')) {
            unset($context['filters']['email']);

            return $this->collectionProvider->provide($operation, $uriVariables, $context);
        }

        // Unprivileged users: restrict visible rows.
        // Field restriction (email/phone/roles) is handled separately by
        // UserSerializerContextBuilder, which swaps the normalization group to
        // "user:read:public" before the serializer runs.

        // Build a visibility-scoped QueryBuilder and apply all API Platform
        //    extensions on top (so search filters, ordering and pagination work).
        if (!$currentUser instanceof User) {
            return [];
        }

        $qb = $this->userRepository->createQueryBuilder('u');

        $qb->andWhere(
            $qb->expr()->orX(
                // The user themselves.
                'u = :currentUser',
                // Relationships the current user initiated.
                $qb->expr()->exists(
                    'SELECT 1 FROM '.UserRelUser::class.' uru1
                     WHERE uru1.user = :currentUser
                       AND uru1.friend = u
                       AND uru1.relationType NOT IN (:deletedRel)'
                ),
                // Relationships where the current user is the target.
                $qb->expr()->exists(
                    'SELECT 1 FROM '.UserRelUser::class.' uru2
                     WHERE uru2.friend = :currentUser
                       AND uru2.user = u
                       AND uru2.relationType NOT IN (:deletedRel)'
                ),
            )
        )
            ->setParameter('currentUser', $currentUser->getId())
            ->setParameter('deletedRel', [UserRelUser::USER_RELATION_TYPE_DELETED])
        ;

        // Unprivileged callers receive the "user:read:public" group (no email), so
        // the email search filter must not run for them: over the scoped set it is an
        // enumeration oracle. Drop it before the FilterExtension reads the filters.
        unset($context['filters']['email']);

        $queryNameGenerator = new QueryNameGenerator();
        $items = [];

        foreach ($this->extensions as $extension) {
            $extension->applyToCollection($qb, $queryNameGenerator, User::class, $operation, $context);

            if (
                $extension instanceof QueryResultCollectionExtensionInterface
                && $extension->supportsResult(User::class, $operation, $context)
            ) {
                $items = $extension->getResult($qb, User::class, $operation, $context);
            }
        }

        return [] !== $items ? $items : $qb->getQuery()->getResult();
    }
}
