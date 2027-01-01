<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Forum;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Additional read restriction for the posts of a forum, the one of the thread page: a learner reads the approved
 * posts and their own, in a category, a forum and a thread that are visible. The link of a post does not tell it,
 * because it is published even when the post waits for approval. This does not grant access.
 */
final class ForumPostVisibility
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CidReqHelper $cidReqHelper,
        private readonly ForumGroupAccess $forumGroupAccess,
    ) {}

    public function canAccessNode(ResourceNode $node, ?User $user): bool
    {
        if (null === $node->getId()) {
            return true;
        }

        $post = $this->findPostOfNode($node);
        $forum = $post?->getForum();
        if (null === $post || !$forum instanceof CForum || ($user instanceof User && $this->forumGroupAccess->isTeacher($forum, $user))) {
            return true;
        }

        $isAuthor = $user instanceof User && $post->getUser()->getId() === $user->getId();
        // A post hidden by a teacher is not visible. The status only matters in a moderated forum.
        $isApproved = $post->getVisible()
            && (!$forum->isModerated() || \in_array($post->getStatus(), [null, CForumPost::STATUS_VALIDATED], true));
        if (!$isAuthor && !$isApproved) {
            return false;
        }

        foreach ([$forum->getForumCategory(), $forum, $post->getThread()] as $container) {
            if (null !== $container && !$this->isOpen($container->getResourceNode())) {
                return false;
            }
        }

        return true;
    }

    /**
     * The link of the session decides when there is one, and the link of the base course otherwise.
     */
    private function isOpen(?ResourceNode $node): bool
    {
        $courseId = $this->cidReqHelper->getDoctrineCourseEntity()?->getId();
        $sessionId = $this->cidReqHelper->getDoctrineSessionEntity()?->getId();

        $isOpen = false;
        foreach ($node?->getResourceLinks() ?? [] as $link) {
            if (null !== $courseId && $link->getCourse()?->getId() !== $courseId) {
                continue;
            }

            $isPublished = ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility();
            $linkSessionId = $link->getSession()?->getId();
            if (null !== $linkSessionId && $linkSessionId === $sessionId) {
                return $isPublished;
            }

            if (null === $linkSessionId || null === $courseId) {
                $isOpen = $isOpen || $isPublished;
            }
        }

        return $isOpen;
    }

    private function findPostOfNode(ResourceNode $node): ?CForumPost
    {
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $criteria = ['resourceNode' => $ancestor];

            switch ($ancestor->getResourceType()->getTitle()) {
                case 'forum_posts':
                    return $this->entityManager->getRepository(CForumPost::class)->findOneBy($criteria);

                case 'forum_attachments':
                    return $this->entityManager->getRepository(CForumAttachment::class)->findOneBy($criteria)?->getPost();
            }
        }

        return null;
    }
}
