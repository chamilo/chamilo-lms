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
            || $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')
        ) {
            return;
        }

        // Without a course, CidFilter already returns nothing.
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        if (!$course instanceof Course) {
            return;
        }

        $post = $queryBuilder->getRootAliases()[0];
        if (CForumAttachment::class === $resourceClass) {
            $attachment = $post;
            $post = $queryNameGenerator->generateJoinAlias('forum_visible_post');
            $queryBuilder->innerJoin("$attachment.post", $post);
        }

        $user = $this->security->getUser();
        $this->forumPostVisibility->restrictPosts(
            $queryBuilder,
            $post,
            $course,
            $this->cidReqHelper->getDoctrineSessionEntity(),
            $user instanceof User ? $user : null,
        );
    }
}
