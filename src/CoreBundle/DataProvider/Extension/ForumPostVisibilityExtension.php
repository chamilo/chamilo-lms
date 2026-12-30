<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Service\Forum\ForumGroupAccess;
use Chamilo\CoreBundle\Service\Forum\ForumPostVisibility;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/** Leaves out the posts that the thread page hides from a learner, in addition to existing collection ACLs. */
final readonly class ForumPostVisibilityExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
        private CidReqHelper $cidReqHelper,
        private ForumPostVisibility $forumPostVisibility,
        private ForumGroupAccess $forumGroupAccess,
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
        $rootAlias = $queryBuilder->getRootAliases()[0];

        if (ResourceNode::class === $resourceClass) {
            $this->forumPostVisibility->restrictNodes($queryBuilder, $rootAlias, $user);

            return;
        }

        if (ResourceFile::class === $resourceClass) {
            $node = $queryNameGenerator->generateJoinAlias('forum_visible_node');
            $queryBuilder->leftJoin("$rootAlias.resourceNode", $node);
            $this->forumPostVisibility->restrictNodes($queryBuilder, $node, $user);

            return;
        }

        if (null !== $user && $this->forumGroupAccess->teachesCurrentCourse($user)) {
            return;
        }

        // Without a course, CidFilter already returns nothing.
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        if (!$course instanceof Course) {
            return;
        }

        $this->forumPostVisibility->restrictPosts(
            $queryBuilder,
            CForumAttachment::class === $resourceClass ? "pv_post.iid = IDENTITY($rootAlias.post)" : "pv_post.iid = $rootAlias.iid",
            $course,
            $this->cidReqHelper->getDoctrineSessionEntity(),
            $user,
        );
    }
}
