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
use Chamilo\CourseBundle\Entity\CForumThread;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Additional read restriction for the threads and posts of a forum, the one of the thread page: a learner reads the approved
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

        $content = $this->findContentOfNode($node);
        $forum = $content?->getForum();
        if (null === $content || !$forum instanceof CForum || ($user instanceof User && $this->forumGroupAccess->isTeacher($forum, $user, $node))) {
            return true;
        }

        $isAuthor = $user instanceof User && $content->getUser()->getId() === $user->getId();
        if (!$isAuthor && !($content instanceof CForumPost ? $this->isApproved($content) : $this->hasReadablePost($content, $user))) {
            return false;
        }

        [$courseId, $sessionId] = $this->getContext($node);
        $thread = $content instanceof CForumPost ? $content->getThread() : $content;
        foreach ([$forum->getForumCategory(), $forum, $thread] as $container) {
            if (null !== $container && !$this->isOpen($container->getResourceNode(), $courseId, $sessionId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Same rule for a query on the posts of a course. The caller leaves out the teachers.
     *
     * A counting subquery and no join in the main query: API Platform repeats those joins in a second query inside
     * the first one, and MariaDB then took minutes only to choose their order.
     *
     * @param string $matchingPost the condition that ties the post pv_post to the main query, never from request data
     */
    public function restrictPosts(QueryBuilder $queryBuilder, string $matchingPost, Course $course, ?Session $session, ?User $user): void
    {
        $queryBuilder
            ->andWhere(
                '(SELECT COUNT(pv_post.iid) FROM '.CForumPost::class.' pv_post'
                .' JOIN pv_post.forum pv_forum JOIN pv_post.thread pv_thread LEFT JOIN pv_forum.forumCategory pv_category'
                ." WHERE $matchingPost"
                .' AND ((pv_post.visible = true AND (pv_post.status = :pv_validated OR pv_post.status IS NULL))'
                .' OR IDENTITY(pv_post.user) = :pv_user)'
                .' AND ('.$this->openCondition('pv_forum', $session).')'
                .' AND ('.$this->openCondition('pv_thread', $session).')'
                .' AND (pv_category.iid IS NULL OR '.$this->openCondition('pv_category', $session).')) > 0'
            )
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
     * The generic lists of nodes and files have no course to check the rules above, so they show the content of a
     * group forum, and the posts that are not approved, to their creator only. The forum tool lists them to the others.
     */
    public function restrictNodes(QueryBuilder $queryBuilder, string $nodeAlias, ?User $user): void
    {
        $ofGroup = "pvn_forum%1\$s.forumOfGroup NOT IN ('', '0')";
        $approved = '%1$s.visible = true AND (%1$s.status = :pvn_validated OR %1$s.status IS NULL)';
        $closedPost = "(pvn_forum%1\$s.iid IS NULL OR $ofGroup OR NOT (".\sprintf($approved, 'pvn_post%1$s').'))';

        // One NOT EXISTS per relation: no index serves an OR between them.
        $closed = [
            '_f' => 'SELECT pvn_forum%1$s.iid FROM '.CForum::class." pvn_forum%1\$s WHERE pvn_forum%1\$s.resourceNode = $nodeAlias AND $ofGroup",
            '_t' => 'SELECT pvn_thread%1$s.iid FROM '.CForumThread::class.' pvn_thread%1$s JOIN pvn_thread%1$s.forum pvn_forum%1$s'
                ." WHERE pvn_thread%1\$s.resourceNode = $nodeAlias AND ($ofGroup OR NOT EXISTS (SELECT pvn_open.iid FROM ".CForumPost::class
                .' pvn_open WHERE pvn_open.thread = pvn_thread%1$s AND '.\sprintf($approved, 'pvn_open').'))',
            '_p' => 'SELECT pvn_post%1$s.iid FROM '.CForumPost::class.' pvn_post%1$s LEFT JOIN pvn_post%1$s.forum pvn_forum%1$s'
                ." WHERE pvn_post%1\$s.resourceNode = $nodeAlias AND $closedPost",
            '_a' => 'SELECT pvn_file%1$s.iid FROM '.CForumAttachment::class.' pvn_file%1$s JOIN pvn_file%1$s.post pvn_post%1$s'
                ." LEFT JOIN pvn_post%1\$s.forum pvn_forum%1\$s WHERE pvn_file%1\$s.resourceNode = $nodeAlias AND $closedPost",
        ];
        foreach ($closed as $suffix => $dql) {
            $queryBuilder->andWhere("$nodeAlias.creator = :pvn_user OR NOT EXISTS (".\sprintf($dql, $suffix).')');
        }
        $queryBuilder
            ->setParameter('pvn_user', (int) $user?->getId())
            ->setParameter('pvn_validated', CForumPost::STATUS_VALIDATED)
        ;
    }

    private function isApproved(CForumPost $post): bool
    {
        return $post->getVisible() && \in_array($post->getStatus(), [null, CForumPost::STATUS_VALIDATED], true);
    }

    /**
     * A thread is published before its first post is approved, and it has the title of that post.
     */
    private function hasReadablePost(CForumThread $thread, ?User $user): bool
    {
        $counts = $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.iid) AS total')
            ->addSelect(
                'SUM(CASE WHEN (p.visible = true AND (p.status = :validated OR p.status IS NULL)) OR IDENTITY(p.user) = :user'
                .' THEN 1 ELSE 0 END) AS readable'
            )
            ->from(CForumPost::class, 'p')
            ->where('p.thread = :thread')
            ->setParameter('validated', CForumPost::STATUS_VALIDATED)
            ->setParameter('user', (int) $user?->getId())
            ->setParameter('thread', (int) $thread->getIid())
            ->getQuery()
            ->getSingleResult()
        ;

        return 0 === (int) $counts['total'] || (int) $counts['readable'] > 0;
    }

    /**
     * The course and the session of the request or, when a file is opened without them, those of its link.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function getContext(ResourceNode $node): array
    {
        $courseId = $this->cidReqHelper->getDoctrineCourseEntity()?->getId();
        if (null !== $courseId) {
            return [$courseId, $this->cidReqHelper->getDoctrineSessionEntity()?->getId()];
        }

        $link = $node->getResourceLinks()->first() ?: null;

        return [$link?->getCourse()?->getId(), $link?->getSession()?->getId()];
    }

    /**
     * The link of the session decides when there is one, and the link of the base course otherwise.
     */
    private function isOpen(?ResourceNode $node, ?int $courseId, ?int $sessionId): bool
    {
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

    private function findContentOfNode(ResourceNode $node): CForumPost|CForumThread|null
    {
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $criteria = ['resourceNode' => $ancestor];

            switch ($ancestor->getResourceType()->getTitle()) {
                case 'forum_threads':
                    return $this->entityManager->getRepository(CForumThread::class)->findOneBy($criteria);

                case 'forum_posts':
                    return $this->entityManager->getRepository(CForumPost::class)->findOneBy($criteria);

                case 'forum_attachments':
                    return $this->entityManager->getRepository(CForumAttachment::class)->findOneBy($criteria)?->getPost();
            }
        }

        return null;
    }
}
