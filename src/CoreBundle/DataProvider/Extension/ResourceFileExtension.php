<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\ResourceNodeListAccess;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Restricts the `/api/resource_files` collection to rows the requester may VIEW.
 *
 * Without this extension the GetCollection — gated only by ROLE_USER — would
 * return every row in `resource_file` to any authenticated user, leaking
 * uploader-supplied `originalName` values (frequently sensitive, e.g.
 * "firstname.lastname.cv.pdf") across the entire platform.
 *
 * Administrators see every file; the others see the files of the nodes that ResourceNodeListAccess lists.
 */
final class ResourceFileExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly ResourceNodeListAccess $listAccess,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (ResourceFile::class !== $resourceClass) {
            return;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            // GetCollection requires ROLE_USER; reaching this branch means an
            // unexpected token shape. Deny by returning an impossible predicate.
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];
        $queryBuilder->innerJoin("$rootAlias.resourceNode", 'rf_acl_node');
        $this->listAccess->restrict($queryBuilder, 'rf_acl_node', $user);
    }
}
