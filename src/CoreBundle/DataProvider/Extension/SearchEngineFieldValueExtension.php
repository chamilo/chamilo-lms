<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\SearchEngineFieldValue;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Lists the search field values of one resource node (resourceNode filter) only to whoever may see that node.
 */
final readonly class SearchEngineFieldValueExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
        private EntityManagerInterface $entityManager,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (SearchEngineFieldValue::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $filter = $context['filters']['resourceNode'] ?? null;
        if (\is_array($filter) && 1 === \count($filter)) {
            $filter = reset($filter);
        }

        $nodeId = 0;
        if (\is_int($filter) || (\is_string($filter) && ctype_digit($filter))) {
            $nodeId = (int) $filter;
        } elseif (\is_string($filter) && preg_match('#^/api/resource_nodes/(\d+)$#', $filter, $matches)) {
            $nodeId = (int) $matches[1];
        }

        $node = $nodeId > 0 ? $this->entityManager->find(ResourceNode::class, $nodeId) : null;
        if (!$node instanceof ResourceNode || !$this->security->isGranted('VIEW', $node)) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        // The search filter can ignore a value that this extension accepts, so the node is always applied here.
        $alias = $queryBuilder->getRootAliases()[0];
        $queryBuilder
            ->andWhere("$alias.resourceNode = :sefv_node")
            ->setParameter('sefv_node', $nodeId)
        ;
    }
}
