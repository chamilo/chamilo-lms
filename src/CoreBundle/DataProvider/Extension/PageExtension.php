<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\Page;
use Chamilo\CoreBundle\Entity\PageCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

final class PageExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlRepository $accessUrlRepository,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    /**
     * @param array<string, mixed> $identifiers
     * @param array<string, mixed> $context
     */
    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    private function addWhere(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        if (Page::class !== $resourceClass) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];

        $url = $this->accessUrlHelper->getCurrent();

        // The access URL is resolved from the request Host, which does not by itself prove the
        // caller belongs to it (see PageCreationProcessor). Anonymous visitors have no membership
        // to check (public pages must stay reachable); an authenticated caller must belong to the
        // resolved URL, or — for a ROLE_GLOBAL_ADMIN — manage it within their own subtree, not
        // platform-wide. Anyone else authenticated gets no rows at all.
        $currentUser = $this->security->getUser();
        if ($currentUser instanceof User) {
            $managed = $this->security->isGranted('ROLE_GLOBAL_ADMIN')
                && $this->accessUrlScopeHelper->isUrlManaged($currentUser, (int) $url->getId());
            if (!$managed && !$this->accessUrlRepository->isUrlActiveForUser($url, $currentUser)) {
                $queryBuilder->andWhere('1 = 0');

                return;
            }
        }

        // Url filter by default.
        $queryBuilder
            ->andWhere("$alias.url = :url")
            ->setParameter('url', $url->getId())
            ->innerJoin(
                "$alias.category",
                'category',
            )
        ;

        if (!$this->security->isGranted('ROLE_ADMIN')) {
            $queryBuilder->andWhere("$alias.enabled = 1")
                ->andWhere(
                    $queryBuilder->expr()->notIn(
                        'category.title',
                        PageCategory::ADMIN_BLOCKS_CATEGORIES,
                    )
                )
            ;
        }

        if (!$this->security->isGranted('IS_AUTHENTICATED')) {
            $queryBuilder
                ->andWhere(
                    $queryBuilder->expr()->in('category.title', ':anon_categories')
                )
                ->setParameter(
                    'anon_categories',
                    PageCategory::ANONYMOUS_CATEGORIES
                )
            ;
        }
    }
}
