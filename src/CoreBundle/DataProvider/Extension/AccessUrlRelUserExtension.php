<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Scopes the /api/access_url_rel_users collection to the URLs a ROLE_GLOBAL_ADMIN manages
 * (AccessUrlScopeHelper), the same subtree restriction AccessUrlRelUserVoter applies to the
 * item/write operations. An unrestricted admin sees every relation, unchanged.
 */
final class AccessUrlRelUserExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly AccessUrlScopeHelper $accessUrlScope,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (AccessUrlRelUser::class !== $resourceClass) {
            return;
        }

        /** @var User|null $currentUser */
        $currentUser = $this->security->getUser();
        if (null === $currentUser) {
            throw new AccessDeniedException('Access Denied AccessUrlRelUser');
        }

        if ($this->accessUrlScope->isUnrestricted($currentUser)) {
            return;
        }

        $managedUrlIds = $this->accessUrlScope->getManagedUrlIds($currentUser);
        $alias = $queryBuilder->getRootAliases()[0];

        $queryBuilder
            ->andWhere(\sprintf('%s.url IN (:managed_url_ids)', $alias))
            ->setParameter('managed_url_ids', $managedUrlIds ?? [])
        ;
    }
}
