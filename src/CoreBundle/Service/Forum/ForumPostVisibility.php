<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Forum;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Additional read restriction for the posts of a forum, the one of the thread page: a learner reads the approved
 * posts and their own, in a category, a forum and a thread that are visible. The link of a post does not tell it,
 * because it is published even when the post waits for approval. This does not grant access.
 */
final readonly class ForumPostVisibility
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CidReqHelper $cidReqHelper,
        private ForumGroupAccess $forumGroupAccess,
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
        $isApproved = $post->getVisible() && \in_array($post->getStatus(), [null, CForumPost::STATUS_VALIDATED], true);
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
     * Same rule for a query on the posts of a course. The caller leaves out the teachers.
     */
    public function restrictPosts(QueryBuilder $queryBuilder, string $postAlias, Course $course, ?Session $session, ?User $user): void
    {
        $queryBuilder
            ->innerJoin("$postAlias.forum", 'pv_forum')
            ->innerJoin("$postAlias.thread", 'pv_thread')
            ->leftJoin('pv_forum.forumCategory', 'pv_category')
            ->andWhere(
                "($postAlias.visible = true AND ($postAlias.status = :pv_validated OR $postAlias.status IS NULL))"
                ." OR IDENTITY($postAlias.user) = :pv_user"
            )
            ->andWhere($this->openCondition('pv_forum', $session))
            ->andWhere($this->openCondition('pv_thread', $session))
            ->andWhere('pv_category.iid IS NULL OR ('.$this->openCondition('pv_category', $session).')')
            ->setParameter('pv_validated', CForumPost::STATUS_VALIDATED)
            ->setParameter('pv_user', (int) $user?->getId())
            ->setParameter('pv_course', (int) $course->getId())
            ->setParameter('pv_published', ResourceLink::VISIBILITY_PUBLISHED)
        ;

        if (null !== $session) {
            $queryBuilder->setParameter('pv_session', (int) $session->getId());
        }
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

    private function openCondition(string $alias, ?Session $session): string
    {
        $links = 'SELECT %1$s.id FROM '.ResourceLink::class.' %1$s WHERE %1$s.resourceNode = '.$alias.'.resourceNode'
            .' AND %1$s.course = :pv_course AND %1$s.session %2$s';
        $basePublished = 'EXISTS ('.\sprintf($links, $alias.'_base', 'IS NULL')." AND {$alias}_base.visibility = :pv_published)";
        if (null === $session) {
            return $basePublished;
        }

        $sessionLink = \sprintf($links, $alias.'_session', '= :pv_session');
        $sessionPublished = \sprintf($links, $alias.'_open', '= :pv_session')." AND {$alias}_open.visibility = :pv_published";

        return "EXISTS ($sessionPublished) OR (NOT EXISTS ($sessionLink) AND $basePublished)";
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
