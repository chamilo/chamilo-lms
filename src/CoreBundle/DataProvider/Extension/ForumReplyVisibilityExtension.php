<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Forum\ForumReplyVisibility;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/** Applies the forum participation restriction in addition to existing collection ACLs. */
final readonly class ForumReplyVisibilityExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
        private ForumReplyVisibility $visibility,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if (!\in_array($resourceClass, [CForumPost::class, CForumAttachment::class, ResourceNode::class, ResourceFile::class], true)
            || $this->security->isGranted('ROLE_ADMIN')
        ) {
            return;
        }
        $user = $this->security->getUser();
        $user = $user instanceof User ? $user : null;
        $alias = $queryBuilder->getRootAliases()[0];

        switch ($resourceClass) {
            case CForumPost::class:
                $this->visibility->restrictPosts($queryBuilder, "qv_post.iid = $alias.iid", $user);

                break;

            case CForumAttachment::class:
                $this->visibility->restrictPosts($queryBuilder, "qv_post.iid = IDENTITY($alias.post)", $user);

                break;

            case ResourceNode::class:
                $this->visibility->restrictNodes($queryBuilder, $alias, $user);

                break;

            case ResourceFile::class:
                $nodeAlias = $queryNameGenerator->generateJoinAlias('forum_reply_node');
                $queryBuilder->leftJoin("$alias.resourceNode", $nodeAlias);
                $this->visibility->restrictNodes($queryBuilder, $nodeAlias, $user);

                break;
        }
    }
}
