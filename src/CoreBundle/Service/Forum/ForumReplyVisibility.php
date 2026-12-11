<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Forum;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ForumParticipationSettingsHelper;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Additional read restriction for the existing participation setting. This does not grant access:
 * ordinary resource ACLs and course/session/group filters must still apply.
 */
final class ForumReplyVisibility
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ForumParticipationSettingsHelper $settings,
        private readonly CidReqHelper $context,
        private readonly CourseAccessResolver $courseAccessResolver,
        private readonly RequestStack $requestStack,
    ) {}

    public function canReadNode(ResourceNode $node, ?User $user): bool
    {
        if (null === $node->getId()) {
            return true;
        }

        // Forum attachments and posts are separate resource nodes. Also protect their descendants.
        // Skip the restriction query entirely for unrelated resources.
        $ancestor = $node;
        while (null !== $ancestor) {
            if (\in_array($ancestor->getResourceType()->getTitle(), ['forum_posts', 'forum_attachments'], true)) {
                // Resolve the posts of the node first, through their indexed resource node columns. Matching them
                // inside the restriction (restrictNodes) joins with an OR that no index serves: the database then
                // scanned every forum post of the platform, which took minutes on a large one.
                $postIds = $this->findPostIdsOfNode($ancestor);
                if ([] === $postIds) {
                    return true;
                }

                $queryBuilder = $this->entityManager->createQueryBuilder()
                    ->select('COUNT(qv_target.id)')
                    ->from(ResourceNode::class, 'qv_target')
                    ->andWhere('qv_target.id = :qv_target_id')
                    ->setParameter('qv_target_id', $ancestor->getId())
                ;
                // Integers read from the database, so they can be written in the DQL: a bound parameter would be
                // left unused, and rejected by Doctrine, when restrictPosts() has nothing to restrict.
                $this->restrictPosts($queryBuilder, 'qv_post.iid IN ('.implode(',', $postIds).')', $user);

                return (int) $queryBuilder->getQuery()->getSingleScalarResult() > 0;
            }
            $ancestor = $ancestor->getParent();
        }

        return true;
    }

    public function restrictNodes(QueryBuilder $queryBuilder, string $nodeAlias, ?User $user): void
    {
        $template = $this->buildRestriction($queryBuilder, $user);
        if (null === $template) {
            return;
        }

        // Match the mapped forum post/attachment nodes and their immediate children by indexed relations. One
        // NOT EXISTS per relation, not one with OR between them: no index serves such an OR, and the database then
        // scanned every forum post of the platform for each node, which took minutes on a large one.
        // NOT EXISTS (a OR b) is NOT EXISTS (a) AND NOT EXISTS (b). Each one gets its own aliases, as DQL requires.
        $attachmentJoin = ' JOIN qv_post.attachments qv_attachment';
        $relations = [
            '' => ['', 'IDENTITY(qv_post.resourceNode) = %node%.id'],
            '_parent' => ['', 'IDENTITY(qv_post.resourceNode) = IDENTITY(%node%.parent)'],
            '_attachment' => [$attachmentJoin, 'IDENTITY(qv_attachment.resourceNode) = %node%.id'],
            '_attachment_parent' => [$attachmentJoin, 'IDENTITY(qv_attachment.resourceNode) = IDENTITY(%node%.parent)'],
        ];
        foreach ($relations as $suffix => [$join, $matchingPost]) {
            $dql = strtr($template, ['%join%' => $join, '%match%' => $matchingPost]);
            if ('' !== $suffix) {
                // Rename the aliases, never the :qv_ parameters, which every clause shares.
                $dql = (string) preg_replace('/(?<![:\w])(qv_[a-z_]+)/', '$1'.$suffix, $dql);
            }
            $queryBuilder->andWhere(str_replace('%node%', $nodeAlias, $dql));
        }
    }

    /**
     * Filter before pagination and counting. The matching condition is internal DQL constructed
     * from the ORM aliases, never from request data.
     */
    public function restrictPosts(QueryBuilder $queryBuilder, string $matchingPost, ?User $user): void
    {
        $template = $this->buildRestriction($queryBuilder, $user);
        if (null !== $template) {
            $queryBuilder->andWhere(strtr($template, ['%join%' => '', '%match%' => $matchingPost]));
        }
    }

    /**
     * The restriction as a NOT EXISTS over the matching posts, with the placeholders %join% (extra joins from
     * qv_post) and %match% (which posts), or null when nothing is restricted. Binds its parameters.
     */
    private function buildRestriction(QueryBuilder $queryBuilder, ?User $user): ?string
    {
        $courseCondition = $this->restrictedCourseCondition($queryBuilder);
        if (null === $courseCondition && !$this->hasQuestionAnswerForums()) {
            return null;
        }
        $moderatorCondition = $this->moderatorCondition($queryBuilder, $user);
        $participationCondition = '';
        $questionAnswerCondition = '';
        if ($user instanceof User && null !== $user->getId()) {
            $participationCondition = ' AND NOT EXISTS (SELECT qv_own.iid FROM '.CForumPost::class.' qv_own'
                .' WHERE qv_own.thread = qv_post.thread AND qv_own.user = :qv_user)';
            $questionAnswerCondition = ' AND qv_post.user <> :qv_user'
                .' AND NOT EXISTS (SELECT qv_answer.iid FROM '.CForumPost::class.' qv_answer'
                .' WHERE qv_answer.thread = qv_post.thread AND qv_answer.user = :qv_user'
                .' AND qv_answer.postDate <= :qv_cutoff)';
            $queryBuilder->setParameter('qv_user', $user->getId());
            $queryBuilder->setParameter('qv_cutoff', ForumQuestionAnswer::cutoff());
        }

        // In Q&A the opening question is the actual first post, not the first visible
        // answer. Hiding the question must never reveal a classmate's answer instead.
        $earlier = ' WHERE qv_earlier.thread = qv_post.thread AND qv_earlier.forum = qv_post.forum';
        $earlierDate = ' AND (qv_earlier.postDate < qv_post.postDate'
            .' OR (qv_earlier.postDate = qv_post.postDate AND qv_earlier.iid < qv_post.iid))';
        $questionAnswerRestriction = '(qv_forum.questionAnswer = true'.$questionAnswerCondition
            .' AND EXISTS (SELECT qv_qa_earlier.iid FROM '.CForumPost::class.' qv_qa_earlier'
            .str_replace('qv_earlier', 'qv_qa_earlier', $earlier.$earlierDate).'))';
        $restriction = $questionAnswerRestriction;
        if (null !== $courseCondition) {
            $restriction .= ' OR (qv_forum.questionAnswer = false AND ('.$courseCondition.')'.$participationCondition
                .' AND (qv_post.visible = false OR (qv_post.status IS NOT NULL AND qv_post.status <> :qv_validated)'
                .' OR EXISTS (SELECT qv_earlier.iid FROM '.CForumPost::class.' qv_earlier'
                .$earlier.' AND qv_earlier.visible = true AND (qv_earlier.status IS NULL OR qv_earlier.status = :qv_validated)'
                .$earlierDate.')))';
            $queryBuilder->setParameter('qv_validated', CForumPost::STATUS_VALIDATED);
        }

        return 'NOT EXISTS (SELECT qv_post.iid FROM '.CForumPost::class.' qv_post%join%'
            .' JOIN qv_post.resourceNode qv_post_node'
            .' JOIN qv_post.forum qv_forum'
            .' JOIN qv_post.thread qv_thread'
            .' JOIN qv_thread.resourceNode qv_thread_node'
            .' JOIN qv_thread_node.resourceLinks qv_link'
            .' WHERE (%match%) AND qv_link.course IS NOT NULL'
            .$moderatorCondition.' AND ('.$restriction.'))';
    }

    /**
     * The posts that restrictNodes() matches for a node: the post of the node or of its parent, and the post of an
     * attachment that is the node or its parent.
     *
     * @return int[]
     */
    private function findPostIdsOfNode(ResourceNode $node): array
    {
        $nodeIds = [(int) $node->getId()];
        $parentId = $node->getParent()?->getId();
        if (null !== $parentId) {
            $nodeIds[] = (int) $parentId;
        }

        $postIds = $this->entityManager->createQueryBuilder()
            ->select('qv_node_post.iid')
            ->from(CForumPost::class, 'qv_node_post')
            ->andWhere('IDENTITY(qv_node_post.resourceNode) IN (:qv_node_ids)')
            ->setParameter('qv_node_ids', $nodeIds)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $attachmentPostIds = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(qv_node_attachment.post)')
            ->from(CForumAttachment::class, 'qv_node_attachment')
            ->andWhere('IDENTITY(qv_node_attachment.resourceNode) IN (:qv_node_ids)')
            ->setParameter('qv_node_ids', $nodeIds)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_values(array_unique(array_filter(
            array_map('intval', array_merge($postIds, $attachmentPostIds)),
            static fn (int $postId): bool => $postId > 0,
        )));
    }

    private function hasQuestionAnswerForums(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        $key = '_forum_question_answer_exists';
        if ($request?->attributes->has($key)) {
            return (bool) $request->attributes->get($key);
        }
        $exists = [] !== $this->entityManager->createQueryBuilder()
            ->select('qa_forum.iid')
            ->from(CForum::class, 'qa_forum')
            ->andWhere('qa_forum.questionAnswer = true')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $request?->attributes->set($key, $exists);

        return $exists;
    }

    /**
     * Generic resource writes must not bypass the dedicated Q&A post processors.
     */
    public function canMutateQuestionAnswerNode(ResourceNode $node, ?User $user): bool
    {
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $type = $ancestor->getResourceType()->getTitle();
            if (!\in_array($type, ['forum_posts', 'forum_attachments'], true)) {
                continue;
            }
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->select('COUNT(qv_post.iid)')
                ->from(CForumPost::class, 'qv_post')
                ->join('qv_post.forum', 'qv_forum')
                ->join('qv_post.thread', 'qv_thread')
                ->join('qv_thread.resourceNode', 'qv_thread_node')
                ->join('qv_thread_node.resourceLinks', 'qv_link')
                ->andWhere('qv_forum.questionAnswer = true AND qv_link.course IS NOT NULL')
                ->setParameter('qa_node', $ancestor->getId())
            ;
            if ('forum_posts' === $type) {
                $queryBuilder->andWhere('IDENTITY(qv_post.resourceNode) = :qa_node');
            } else {
                $queryBuilder->andWhere('EXISTS (SELECT qa_attachment.iid FROM '.CForumAttachment::class.' qa_attachment'
                    .' WHERE qa_attachment.post = qv_post AND IDENTITY(qa_attachment.resourceNode) = :qa_node)');
            }
            $moderator = $this->moderatorCondition($queryBuilder, $user);
            if ('' !== $moderator) {
                $queryBuilder->andWhere(substr($moderator, 5));
            }

            return 0 === (int) $queryBuilder->getQuery()->getSingleScalarResult();
        }

        return true;
    }

    /**
     * Evaluate explicit overrides once, not once per thread. An unrestricted course must never
     * inherit the policy of an unrelated course from the request context.
     */
    private function restrictedCourseCondition(QueryBuilder $queryBuilder): ?string
    {
        $default = $this->settings->areRepliesHiddenForCourseChoice(null);
        $on = $this->settings->areRepliesHiddenForCourseChoice('true');
        $off = $this->settings->areRepliesHiddenForCourseChoice('false');
        if ($default === $on && $default === $off) {
            return $default ? '1 = 1' : null;
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('qv_setting.cId AS courseId', 'qv_setting.value AS value')
            ->from(CCourseSetting::class, 'qv_setting')
            ->andWhere('qv_setting.variable = :qv_variable')
            ->setParameter('qv_variable', ForumParticipationSettingsHelper::REPLIES_AFTER_PARTICIPATION)
            ->getQuery()->getArrayResult()
        ;
        $byCourse = [];
        foreach ($rows as $row) {
            $courseId = (int) $row['courseId'];
            $effective = match (ForumParticipationSettingsHelper::normalizeCourseValue(
                ForumParticipationSettingsHelper::REPLIES_AFTER_PARTICIPATION,
                $row['value'],
            )) {
                'true' => $on,
                'false' => $off,
                default => $default,
            };
            // Duplicate conflicting settings must not accidentally expose a reply.
            $byCourse[$courseId] = ($byCourse[$courseId] ?? false) || $effective;
        }
        $exceptions = array_keys(array_filter($byCourse, static fn (bool $value): bool => $value !== $default));
        if ([] === $exceptions) {
            return $default ? '1 = 1' : null;
        }
        $queryBuilder->setParameter('qv_course_exceptions', $exceptions);

        return 'IDENTITY(qv_link.course) '.($default ? 'NOT IN' : 'IN').' (:qv_course_exceptions)';
    }

    /**
     * A teacher in course A must not bypass course B's participation setting. Exempt only a
     * link matching the actual resolved moderator context; group tutors are scoped to their group.
     */
    private function moderatorCondition(QueryBuilder $queryBuilder, ?User $user): string
    {
        if (!$user instanceof User || !$this->requestStack->getCurrentRequest()?->hasSession()) {
            return '';
        }
        $course = $this->context->getDoctrineCourseEntity();
        if (null === $course) {
            return '';
        }
        $session = $this->context->getDoctrineSessionEntity();
        if (null !== $session && !$session->hasCourse($course)) {
            return '';
        }
        $roles = $this->courseAccessResolver->resolveCourseRoles($user, $course, $session);
        $courseModerator = \in_array('ROLE_CURRENT_COURSE_TEACHER', $roles, true)
            || \in_array('ROLE_CURRENT_COURSE_SESSION_TEACHER', $roles, true);
        $group = $this->context->getDoctrineGroupEntity();
        $groupModerator = null !== $group && \in_array(
            'ROLE_CURRENT_COURSE_GROUP_TEACHER',
            $this->courseAccessResolver->resolveGroupRoles($user, $course, $group, $session),
            true,
        );
        if (!$courseModerator && !$groupModerator) {
            return '';
        }

        // Use NOT EXISTS rather than NOT over nullable foreign keys: SQL's UNKNOWN must not
        // accidentally exclude a restriction on a different session or group.
        $condition = ' AND NOT EXISTS (SELECT qv_moderated.id FROM '.ResourceLink::class.' qv_moderated'
            .' WHERE qv_moderated.id = qv_link.id AND qv_moderated.course = :qv_moderator_course';
        $queryBuilder->setParameter('qv_moderator_course', $course->getId());
        if (null === $session) {
            $condition .= ' AND qv_moderated.session IS NULL';
        } else {
            $condition .= ' AND qv_moderated.session = :qv_moderator_session';
            $queryBuilder->setParameter('qv_moderator_session', $session->getId());
        }
        if (!$courseModerator && null !== $group) {
            $condition .= ' AND qv_moderated.group = :qv_moderator_group';
            $queryBuilder->setParameter('qv_moderator_group', $group->getIid());
        }

        return $condition.')';
    }
}
