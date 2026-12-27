<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Service\Forum\ForumGroupAccess;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/** Leaves out the posts of the group forums that are closed to the user, in addition to existing collection ACLs. */
final readonly class ForumGroupAccessExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
        private CidReqHelper $cidReqHelper,
        private ForumGroupAccess $forumGroupAccess,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if (!\in_array($resourceClass, [CForumPost::class, CForumAttachment::class], true)
            || $this->security->isGranted('ROLE_ADMIN')
        ) {
            return;
        }

        // Without a course, CidFilter already returns nothing.
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        if (!$course instanceof Course) {
            return;
        }

        $user = $this->security->getUser();
        $deniedForumIds = $this->forumGroupAccess->getDeniedForumIds($course, $user instanceof User ? $user : null);
        if ([] === $deniedForumIds) {
            return;
        }

        // No join: see ForumPostVisibility::restrictPosts().
        $rootAlias = $queryBuilder->getRootAliases()[0];
        $post = $queryNameGenerator->generateJoinAlias('forum_group_post');
        $matchingPost = CForumAttachment::class === $resourceClass ? "$post.iid = IDENTITY($rootAlias.post)" : "$post.iid = $rootAlias.iid";
        $parameter = $queryNameGenerator->generateParameterName('denied_group_forums');
        $queryBuilder
            ->andWhere(
                "(SELECT COUNT($post.iid) FROM ".CForumPost::class." $post WHERE $matchingPost AND IDENTITY($post.forum) IN (:$parameter)) = 0"
            )
            ->setParameter($parameter, $deniedForumIds)
        ;
    }
}
