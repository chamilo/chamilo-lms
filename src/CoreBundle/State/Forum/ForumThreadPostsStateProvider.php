<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Forum;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Forum\ForumThreadPosts;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Helpers\ForumParticipationSettingsHelper;
use Chamilo\CoreBundle\Helpers\ForumSessionSharingHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CoreBundle\Service\Forum\ForumQuestionAnswer;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumNotification;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CForumAttachmentRepository;
use Chamilo\CourseBundle\Repository\CForumThreadRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * @implements ProviderInterface<ForumThreadPosts>
 */
final class ForumThreadPostsStateProvider implements ProviderInterface
{
    use ForumCourseSettingHelperTrait;
    use ForumExtraFieldHelperTrait;
    use ForumGradebookGuardTrait;
    use ForumStateHelperTrait;
    use ForumThreadParticipationHelperTrait;
    private const DEFAULT_ITEMS_PER_PAGE = 25;
    private const MAX_ITEMS_PER_PAGE = 100;

    /**
     * @var array<int, string>
     */
    private array $posterAvatarUrlByUserId = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $entityManager,
        private readonly CForumThreadRepository $threadRepository,
        private readonly CForumAttachmentRepository $attachmentRepository,
        private readonly Security $security,
        private readonly SettingsManager $settingsManager,
        private readonly GradebookLinkManager $gradebookLinkManager,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly CourseAccessResolver $courseAccessResolver,
        private readonly CidReqHelper $cidReqHelper,
        private readonly CourseFromRequestHelper $courseFromRequestHelper,
        private readonly IsAllowedToEditHelper $isAllowedToEditHelper,
        private readonly ForumParticipationSettingsHelper $participationSettings,
        private readonly CourseSettingPolicyManager $courseSettingPolicyManager,
        private readonly ForumSessionSharingHelper $forumSessionSharing,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ForumThreadPosts
    {
        $request = $this->requestStack->getCurrentRequest();
        $threadId = $this->resolveThreadId($uriVariables, $request);

        if (null === $request) {
            return ForumThreadPosts::fromArray($threadId, []);
        }

        return ForumThreadPosts::fromArray($threadId, $this->getThreadPosts($threadId, $request));
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private function resolveThreadId(array $uriVariables, ?Request $request): int
    {
        $threadId = $uriVariables['threadId'] ?? null;

        if ($threadId instanceof CForumThread) {
            return (int) $threadId->getIid();
        }

        if (is_numeric($threadId)) {
            return (int) $threadId;
        }

        $requestThreadId = $request?->attributes->get('threadId');
        if (is_numeric($requestThreadId)) {
            return (int) $requestThreadId;
        }

        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function getThreadPosts(int $threadId, Request $request): array
    {
        $this->assertForumMemberAccess($this->security, 'You are not allowed to access this forum thread.');

        $thread = $this->threadRepository->find($threadId);
        if (!$thread instanceof CForumThread) {
            throw new NotFoundHttpException('Forum thread not found.');
        }

        $forum = $thread->getForum();
        if (!$forum instanceof CForum) {
            throw new NotFoundHttpException('Forum not found.');
        }

        $requestedForumId = $request->query->getInt('forumId');
        if ($requestedForumId > 0 && $requestedForumId !== $forum->getIid()) {
            throw new BadRequestHttpException('Forum does not match the requested thread.');
        }

        $course = $this->resolveCourseForRequest($request);
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $includeBaseCourse = $this->forumSessionSharing->includesBaseCourse($session);
        $group = $this->getGroup($this->entityManager, $this->cidReqHelper, $this->security);
        $canManage = $this->isAllowedToEditHelper->check(coach: true);
        $user = $this->getCurrentUser();
        $canSubscribe = !$this->areForumPostNotificationsHidden($course);
        $userPostCount = $this->countUserPostsInThread($this->entityManager, $thread, $user, $course, $session, $includeBaseCourse);
        $questionAnswerLearner = $forum->isQuestionAnswer() && !$canManage
            && !$this->isTeacher($this->security) && !$this->security->isGranted('ROLE_CURRENT_COURSE_GROUP_TEACHER');
        $unlockAt = $questionAnswerLearner ? ForumQuestionAnswer::unlockAt($this->entityManager, $thread, $user) : null;
        $questionAnswerHidden = $questionAnswerLearner && (null === $unlockAt || $unlockAt->getTimestamp() > time());
        $repliesHidden = $forum->isQuestionAnswer()
            ? $questionAnswerHidden
            : 0 === $userPostCount && $this->areThreadRepliesHiddenUntilParticipation($this->participationSettings, $this->security, $course);

        // The thread comes from the URL and the rights below are computed for the course in the
        // request, so the thread has to belong to that course — otherwise managing one course
        // would read the threads of every other one.
        if (!$this->isThreadInCurrentContext($thread, $course, $session, $includeBaseCourse)) {
            throw new NotFoundHttpException('Forum thread not found.');
        }

        // A thread of the base course shown in a session is only managed from the base course.
        $canManageThread = $canManage && $this->isThreadInCurrentContext($thread, $course, $session);

        if (!$canManage) {
            $this->assertResourceIsVisible($thread->getResourceNode());
            $this->assertResourceIsVisible($forum->getResourceNode());

            if (!$this->isForumResourceVisible($thread, $course, $session)) {
                throw new AccessDeniedHttpException('You are not allowed to access this forum thread.');
            }
        }

        $page = max(1, $request->query->getInt('page', 1));
        $itemsPerPage = min(
            self::MAX_ITEMS_PER_PAGE,
            max(1, $request->query->getInt('itemsPerPage', self::DEFAULT_ITEMS_PER_PAGE)),
        );

        $isLearningPathContext = 'learnpath' === strtolower((string) $request->query->get('origin', ''));
        // Inside a learning path, the latest posts come first, so that a learner sees their reply.
        // Elsewhere, a teacher can ask for them to follow the latest activity of a long thread.
        $latestFirst = $isLearningPathContext
            || ($canManage && 'desc' === strtolower((string) $request->query->get('order', '')));

        $ordering = $this->orderThreadPosts(
            $thread,
            $forum,
            $canManage,
            $course,
            $session,
            $includeBaseCourse,
            $latestFirst,
            'flat' !== $this->getViewType($request, $forum),
            $questionAnswerHidden ? 0 : $this->getMaxShownPosts($isLearningPathContext),
            $questionAnswerHidden ? $user : null,
        );
        $orderedPostIds = $ordering['postIds'];
        // Until the user posts in the thread, only its opening post is returned.
        if ($repliesHidden && !$forum->isQuestionAnswer()) {
            $orderedPostIds = null === $ordering['openingPostId'] ? [] : [$ordering['openingPostId']];
        }

        $totalItems = \count($orderedPostIds);
        $totalPages = $totalItems > 0 ? (int) ceil($totalItems / $itemsPerPage) : 0;
        $postIds = \array_slice($orderedPostIds, ($page - 1) * $itemsPerPage, $itemsPerPage);

        $posts = [];
        if ([] !== $postIds) {
            $posts = $this->entityManager->createQueryBuilder()
                ->select('p', 'a')
                ->from(CForumPost::class, 'p')
                ->leftJoin('p.attachments', 'a')
                ->andWhere('p.iid IN (:postIds)')
                ->setParameter('postIds', $postIds)
                ->getQuery()
                ->getResult()
            ;
            $positions = array_flip($postIds);
            usort($posts, static fn (CForumPost $a, CForumPost $b): int => $positions[$a->getIid()] <=> $positions[$b->getIid()]);
        }

        $firstPostId = (int) $ordering['openingPostId'];

        $showPosterAvatar = $this->arePosterImagesAllowed($course);
        $lockedByGradebook = $this->isForumThreadLockedByGradebook(
            $this->gradebookLinkManager,
            $course,
            $session,
            $thread,
        );

        return [
            'forum' => $this->serializeForum($forum, $course),
            'thread' => [
                ...$this->serializeThread(
                    $thread,
                    $course,
                    $session,
                    $canManageThread,
                    $canSubscribe && $this->isSubscribedToThread($course, $user, (int) $thread->getIid()),
                    $canSubscribe,
                    $lockedByGradebook,
                    $group,
                ),
                'threadReplies' => max(0, $this->countContextPosts($thread, $course, $session, $includeBaseCourse) - 1),
                'repliesHiddenUntilParticipation' => $repliesHidden,
                'questionAnswer' => $forum->isQuestionAnswer(),
                'questionAnswerUnlockAt' => $unlockAt?->format(DateTimeInterface::ATOM),
                'participationProgress' => $this->getParticipationProgress($userPostCount, $course),
            ],
            'canReply' => $this->canReply($forum, $thread),
            'canManageThread' => $canManageThread,
            'posts' => array_map(
                fn (CForumPost $post): array => $this->serializePost(
                    $post,
                    $forum,
                    $thread,
                    // From a session, a coach moderates the posts of the session, not those of the base course.
                    $canManage && $this->isPostInCurrentContext($post, $course, $session),
                    $showPosterAvatar,
                    $lockedByGradebook,
                    $course,
                    $session,
                    $group,
                    $firstPostId,
                    $ordering['displayParentIds'][$post->getIid()] ?? null,
                ),
                $posts,
            ),
            'page' => $page,
            'itemsPerPage' => $itemsPerPage,
            'totalItems' => $totalItems,
            'totalPages' => $totalPages,
            'hasNextPage' => $page < $totalPages,
        ];
    }

    /**
     * Only the posts seen in the current context (see ForumStateHelperTrait::addPostContextCondition()).
     * A manager also sees the hidden and pending posts, but only those of their own context.
     */
    private function createPostsQueryBuilder(
        CForumThread $thread,
        CForum $forum,
        bool $canManage,
        Course $course,
        ?Session $session,
        bool $includeBaseCourse,
    ): QueryBuilder {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->from(CForumPost::class, 'p')
            ->andWhere('IDENTITY(p.thread) = :threadId')
            ->andWhere('IDENTITY(p.forum) = :forumId')
            ->setParameter('threadId', $thread->getIid(), Types::INTEGER)
            ->setParameter('forumId', $forum->getIid(), Types::INTEGER)
        ;

        $this->addPostContextCondition($queryBuilder, 'p', $course, $session, $includeBaseCourse);

        $shownToEveryone = 'p.visible = :visible AND (p.status = :validatedStatus OR p.status IS NULL)';
        if ($canManage) {
            $shownToEveryone .= ' OR '.$this->getResourceContextExpression($queryBuilder, 'p', 'managedPostContext', $course, $session, false);
        }

        $queryBuilder
            ->andWhere($shownToEveryone)
            ->setParameter('visible', true, Types::BOOLEAN)
            ->setParameter('validatedStatus', CForumPost::STATUS_VALIDATED, Types::INTEGER)
        ;

        return $queryBuilder;
    }

    /**
     * The posts of the thread the user can see, in the order of the view, as Chamilo 1.11 shows them.
     *
     * The flat view lists them by date. The threaded and nested views walk the thread from its
     * opening post (its oldest post) down to the replies of each post, each reply level sorted by
     * date; a post whose parent is not shown (none, or a parent the user cannot see) is shown as a
     * reply to the opening post. A maximum number of shown posts applies to each reply level of
     * those views, and to the whole flat list, in the order of the view: the latest posts are kept
     * when they come first.
     *
     * @return array{postIds: int[], openingPostId: int|null, displayParentIds: array<int, int|null>}
     */
    private function orderThreadPosts(
        CForumThread $thread,
        CForum $forum,
        bool $canManage,
        Course $course,
        ?Session $session,
        bool $includeBaseCourse,
        bool $latestFirst,
        bool $asTree,
        int $maxShownPosts,
        ?User $questionAnswerLearner = null,
    ): array {
        $queryBuilder = $this->createPostsQueryBuilder($thread, $forum, $canManage, $course, $session, $includeBaseCourse);
        if (null !== $questionAnswerLearner) {
            $openingId = ForumQuestionAnswer::openingPostId($this->entityManager, $thread);
            $queryBuilder->andWhere('(p.iid = :qa_opening OR p.user = :qa_learner)')
                ->setParameter('qa_opening', $openingId ?? 0)
                ->setParameter('qa_learner', $questionAnswerLearner->getId())
            ;
        }
        $rows = $queryBuilder
            ->select('p.iid', 'IDENTITY(p.postParent) AS parentId')
            ->orderBy('p.postDate', 'ASC')
            ->addOrderBy('p.iid', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
        $chronologicalIds = array_map(static fn (array $row): int => (int) $row['iid'], $rows);
        $openingPostId = $chronologicalIds[0] ?? null;

        if (!$asTree) {
            $postIds = $latestFirst ? array_reverse($chronologicalIds) : $chronologicalIds;

            return [
                'postIds' => $maxShownPosts > 0 ? \array_slice($postIds, 0, $maxShownPosts) : $postIds,
                'openingPostId' => $openingPostId,
                'displayParentIds' => [],
            ];
        }

        $shown = array_flip($chronologicalIds);
        $displayParentIds = [];
        $replies = [];
        foreach ($rows as $row) {
            $postId = (int) $row['iid'];
            $parentId = null === $row['parentId'] ? null : (int) $row['parentId'];
            if (null === $parentId || $parentId === $postId || !isset($shown[$parentId])) {
                $parentId = $postId === $openingPostId ? null : $openingPostId;
            }
            $displayParentIds[$postId] = $parentId;
            if (null !== $parentId) {
                $replies[$parentId][] = $postId;
            }
        }

        $postIds = [];
        $visited = [];
        $walk = function (int $postId) use (&$walk, &$postIds, &$visited, $replies, $latestFirst, $maxShownPosts): void {
            $visited[$postId] = true;
            $postIds[] = $postId;
            $children = $replies[$postId] ?? [];
            if ($latestFirst) {
                $children = array_reverse($children);
            }
            if ($maxShownPosts > 0) {
                $children = \array_slice($children, 0, $maxShownPosts);
            }
            foreach ($children as $childId) {
                if (!isset($visited[$childId])) {
                    $walk($childId);
                }
            }
        };
        if (null !== $openingPostId) {
            $walk($openingPostId);
        }

        return ['postIds' => $postIds, 'openingPostId' => $openingPostId, 'displayParentIds' => $displayParentIds];
    }

    /**
     * The view the posts are shown in: the one the user chose, or the default view of the forum.
     */
    private function getViewType(Request $request, CForum $forum): string
    {
        $view = (string) $request->query->get('view', '');
        if (!\in_array($view, ['flat', 'threaded', 'nested'], true)) {
            $view = (string) $forum->getDefaultView();
        }

        return \in_array($view, ['flat', 'threaded', 'nested'], true) ? $view : 'flat';
    }

    /**
     * How many posts of a thread (or of each reply level) the user sees, 0 for all of them. Like
     * Chamilo 1.11, platform administrators see every post, except inside a learning path.
     */
    private function getMaxShownPosts(bool $isLearningPathContext): int
    {
        if (!$isLearningPathContext && $this->security->isGranted('ROLE_ADMIN')) {
            return 0;
        }

        return max(0, (int) $this->settingsManager->getSetting('forum.thread_max_posts_for_non_admins', true));
    }

    /**
     * @return array{postCount: int, requiredPosts: int, percent: int}|null
     */
    private function getParticipationProgress(int $userPostCount, Course $course): ?array
    {
        $requiredPosts = $this->participationSettings->getProgressRequiredPosts($course);

        if (0 === $requiredPosts || $this->isTeacher($this->security)) {
            return null;
        }

        return [
            'postCount' => $userPostCount,
            'requiredPosts' => $requiredPosts,
            'percent' => (int) floor(min($userPostCount, $requiredPosts) * 100 / $requiredPosts),
        ];
    }

    private function assertResourceIsVisible(?ResourceNode $resourceNode): void
    {
        if (null === $resourceNode || !$this->security->isGranted('VIEW', $resourceNode)) {
            throw new AccessDeniedHttpException('You are not allowed to access this resource.');
        }
    }

    /**
     * A thread of the base course is reachable from a session of that course, hence the fallbacks.
     */
    private function resolveCourseForRequest(Request $request): Course
    {
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        if ($course instanceof Course) {
            return $course;
        }

        // This endpoint is served by a dedicated Symfony controller rather than an API Platform
        // operation. Keep the listener-populated session as the primary source, but recover the
        // explicitly validated request context when the session value is temporarily unavailable.
        // The forum member check above still protects non-admin access through the contextual roles.
        $course = $this->courseFromRequestHelper->resolveCourse($request);
        if (!$course instanceof Course) {
            throw new BadRequestHttpException('Missing course id.');
        }

        return $course;
    }

    private function getCurrentUser(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('A valid user is required.');
        }

        return $user;
    }

    private function areForumPostNotificationsHidden(Course $course): bool
    {
        return $this->isCourseSettingEnabled($this->entityManager, $course, 'hide_forum_notifications');
    }

    private function arePosterImagesAllowed(Course $course): bool
    {
        $value = $this->getCourseSettingValue($this->entityManager, $course, 'allow_user_image_forum');
        if (null === $value || '' === trim((string) $value)) {
            return true;
        }

        return $this->isTruthyForumCourseSettingValue($value);
    }

    private function shouldHideForumPostRevisionLanguage(): bool
    {
        return $this->isTruthySetting(
            $this->settingsManager->getSetting('forum.hide_forum_post_revision_language', true),
        );
    }

    private function isSubscribedToThread(Course $course, User $user, int $threadId): bool
    {
        return null !== $this->entityManager->getRepository(CForumNotification::class)->findOneBy([
            'cId' => (int) $course->getId(),
            'userId' => (int) $user->getId(),
            'threadId' => $threadId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeForum(CForum $forum, Course $course): array
    {
        return [
            'iid' => $forum->getIid(),
            'title' => $forum->getTitle(),
            'locked' => $forum->getLocked(),
            'allowAttachments' => $forum->getAllowAttachments(),
            'allowEdit' => $forum->getAllowEdit(),
            'allowNewThreads' => $forum->getAllowNewThreads(),
            'questionAnswer' => $forum->isQuestionAnswer(),
            'moderated' => $forum->isModerated(),
            'approvalDirectPost' => $forum->getApprovalDirectPost(),
            'defaultView' => $forum->getDefaultView() ?: 'flat',
            'startTime' => $this->formatDate($forum->getStartTime()),
            'endTime' => $this->formatDate($forum->getEndTime()),
            'availabilityStatus' => $this->getForumAvailabilityStatus($forum),
            'category' => $this->serializeCategoryDescription($forum, $course),
        ];
    }

    /**
     * @return array{title: string, comment: string}|null
     */
    private function serializeCategoryDescription(CForum $forum, Course $course): ?array
    {
        if (!$this->participationSettings->isCategoryDescriptionShown($course)) {
            return null;
        }

        $category = $forum->getForumCategory();
        if (null === $category || '' === trim((string) $category->getCatComment())) {
            return null;
        }

        return [
            'title' => $category->getTitle(),
            'comment' => (string) $category->getCatComment(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeThread(
        CForumThread $thread,
        Course $course,
        ?Session $session,
        bool $canManage,
        bool $subscribed,
        bool $canSubscribe,
        bool $lockedByGradebook,
        ?CGroup $group,
    ): array {
        $visible = $this->isForumResourceVisible($thread, $course, $session);
        $canMutate = $canManage && !$lockedByGradebook;
        $poster = $thread->getUser();
        $posterRole = $this->getPosterRole($poster, $course, $session, $group);
        $threadDate = $thread->getThreadDate();

        return [
            'iid' => $thread->getIid(),
            'title' => $thread->getTitle(),
            'locked' => $thread->getLocked(),
            'threadDate' => $this->formatDate($threadDate),
            'createdAt' => $this->formatDate($threadDate),
            'date' => $this->formatDate($threadDate),
            'threadDateIso' => $this->formatDateIso($threadDate),
            'createdAtIso' => $this->formatDateIso($threadDate),
            'threadDateTimestamp' => $threadDate?->getTimestamp(),
            'threadRelativeTime' => $this->formatRelativeTimeLabel($threadDate),
            'threadSticky' => $thread->getThreadSticky(),
            'threadVisible' => $visible,
            'threadReplies' => $thread->getThreadReplies(),
            'posterUserId' => $poster instanceof User ? (int) $poster->getId() : 0,
            'posterFullName' => $thread->getPosterFullName(),
            'posterRole' => $posterRole,
            'posterRoleLabel' => $this->getPosterRoleLabel($posterRole),
            'posterIsTeacher' => 'teacher' === $posterRole,
            'subscribed' => $subscribed,
            'canSubscribe' => $canSubscribe,
            'lockedByGradebook' => $lockedByGradebook,
            'gradebookLockedMessage' => $lockedByGradebook ? $this->getForumThreadGradebookLockedMessage() : '',
            'canEdit' => $canMutate,
            'canDelete' => $canMutate,
            'canToggleLock' => $canMutate,
            'canToggleSticky' => $canMutate,
            'canToggleVisibility' => $canMutate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePost(
        CForumPost $post,
        CForum $forum,
        CForumThread $thread,
        bool $canManage,
        bool $showPosterAvatar,
        bool $lockedByGradebook,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        int $firstPostId,
        ?int $displayParentId,
    ): array {
        // A post is only changed from the context it was posted from.
        $canEdit = !$lockedByGradebook
            && $this->isPostInCurrentContext($post, $course, $session)
            && $this->canEditPost($post, $forum, $thread, $canManage);
        $canModerate = $canManage && !$lockedByGradebook;
        $canDelete = $canEdit && (!$forum->isQuestionAnswer() || $canManage);
        $attachments = [];

        foreach ($post->getAttachments() as $attachment) {
            $attachments[] = [
                'iid' => $attachment->getIid(),
                'filename' => $attachment->getFilename(),
                'path' => $attachment->getPath(),
                'size' => $attachment->getSize(),
                'downloadUrl' => $this->attachmentRepository->getResourceFileDownloadUrl(
                    $attachment,
                    array_filter(['cid' => $course->getId(), 'sid' => $session?->getId(), 'gid' => $group?->getIid()]),
                ),
                'canDelete' => $canEdit,
            ];
        }

        $status = $post->getStatus() ?? ($post->getVisible() ? CForumPost::STATUS_VALIDATED : CForumPost::STATUS_WAITING_MODERATION);

        $currentUser = $this->security->getUser();
        $isAuthor = $currentUser instanceof User && $post->getUser()->getId() === $currentUser->getId();
        $revisionRequested = $this->postNeedsRevision($post);
        $revisionLanguage = $this->shouldHideForumPostRevisionLanguage() ? '' : $this->getPostRevisionLanguage($post);
        $poster = $post->getUser();
        $posterRole = $this->getPosterRole($poster, $course, $session, $group);
        $posterAvatarUrl = $showPosterAvatar ? $this->getPosterAvatarUrl($poster) : '';
        $postDate = $post->getPostDate();

        return [
            'iid' => $post->getIid(),
            'title' => $post->getTitle(),
            'postText' => $post->getPostText(),
            'postDate' => $this->formatDate($postDate),
            'createdAt' => $this->formatDate($postDate),
            'date' => $this->formatDate($postDate),
            'sentAt' => $this->formatDate($postDate),
            'postDateIso' => $this->formatDateIso($postDate),
            'createdAtIso' => $this->formatDateIso($postDate),
            'sentAtIso' => $this->formatDateIso($postDate),
            'postDateTimestamp' => $postDate?->getTimestamp(),
            'createdAtTimestamp' => $postDate?->getTimestamp(),
            'postRelativeTime' => $this->formatRelativeTimeLabel($postDate),
            'postParentId' => $post->getPostParent()?->getIid(),
            // The post the threaded and nested views show this post under.
            'displayParentId' => $displayParentId,
            'visible' => $post->getVisible(),
            'status' => $status,
            'statusLabel' => $this->getPostStatusLabel($status),
            'posterUserId' => $poster instanceof User ? (int) $poster->getId() : 0,
            'posterFullName' => $post->getPosterFullName(),
            'posterAvatarUrl' => $posterAvatarUrl,
            'showPosterAvatar' => $showPosterAvatar && '' !== $posterAvatarUrl,
            'posterRole' => $posterRole,
            'posterRoleLabel' => $this->getPosterRoleLabel($posterRole),
            'posterIsTeacher' => 'teacher' === $posterRole,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'canApprove' => $canModerate && CForumPost::STATUS_VALIDATED !== $status,
            'canReject' => $canModerate && CForumPost::STATUS_REJECTED !== $status,
            'canToggleVisibility' => $canModerate,
            'canReplyToPost' => $this->canReply($forum, $thread),
            'canQuote' => $this->canReply($forum, $thread),
            'canMove' => $canModerate && $post->getIid() !== $firstPostId,
            'revisionRequested' => $revisionRequested,
            'revisionLanguage' => $revisionLanguage,
            'canAskRevision' => !$lockedByGradebook && $isAuthor && $this->areForumPostRevisionsEnabled(),
            'canGiveRevision' => !$isAuthor && $revisionRequested && $this->canReply($forum, $thread),
            'canReport' => $this->isReportAvailableForCurrentRequest(),
            'attachments' => $attachments,
        ];
    }

    private function areForumPostRevisionsEnabled(): bool
    {
        return $this->isTruthySetting(
            $this->settingsManager->getSetting('forum.allow_forum_post_revisions', true),
        );
    }

    private function isTruthySetting(mixed $value): bool
    {
        return \in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function postNeedsRevision(CForumPost $post): bool
    {
        return 1 === (int) $this->getExtraFieldValue('forum_post', (int) $post->getIid(), 'ask_for_revision');
    }

    private function getPostRevisionLanguage(CForumPost $post): string
    {
        return (string) ($this->getExtraFieldValue('forum_post', (int) $post->getIid(), 'revision_language') ?? '');
    }
    private function formatDateIso(?DateTimeInterface $date): string
    {
        if (!$date instanceof DateTimeInterface) {
            return '';
        }

        return $date->format(DateTimeInterface::ATOM);
    }

    private function formatRelativeTimeLabel(?DateTimeInterface $date): string
    {
        if (!$date instanceof DateTimeInterface) {
            return '';
        }

        $diffInSeconds = $date->getTimestamp() - time();
        $units = [
            ['unit' => 'year', 'seconds' => 31536000, 'en' => ['year', 'years'], 'es' => ['año', 'años']],
            ['unit' => 'month', 'seconds' => 2592000, 'en' => ['month', 'months'], 'es' => ['mes', 'meses']],
            ['unit' => 'week', 'seconds' => 604800, 'en' => ['week', 'weeks'], 'es' => ['semana', 'semanas']],
            ['unit' => 'day', 'seconds' => 86400, 'en' => ['day', 'days'], 'es' => ['día', 'días']],
            ['unit' => 'hour', 'seconds' => 3600, 'en' => ['hour', 'hours'], 'es' => ['hora', 'horas']],
            ['unit' => 'minute', 'seconds' => 60, 'en' => ['minute', 'minutes'], 'es' => ['minuto', 'minutos']],
            ['unit' => 'second', 'seconds' => 1, 'en' => ['second', 'seconds'], 'es' => ['segundo', 'segundos']],
        ];

        $absoluteDiff = abs($diffInSeconds);
        $locale = strtolower((string) ($this->requestStack->getCurrentRequest()?->getLocale() ?? ''));
        if ($absoluteDiff < 45) {
            return str_starts_with($locale, 'es') ? 'ahora' : 'just now';
        }

        $selected = $units[\count($units) - 1];
        foreach ($units as $unit) {
            if ($absoluteDiff >= $unit['seconds']) {
                $selected = $unit;

                break;
            }
        }

        $amount = (int) round($diffInSeconds / $selected['seconds']);
        if (0 === $amount) {
            $amount = $diffInSeconds < 0 ? -1 : 1;
        }

        $absoluteAmount = abs($amount);
        if (str_starts_with($locale, 'es')) {
            $unit = $selected['es'][1 === $absoluteAmount ? 0 : 1];

            return $amount < 0 ? 'hace '.$absoluteAmount.' '.$unit : 'en '.$absoluteAmount.' '.$unit;
        }

        $unit = $selected['en'][1 === $absoluteAmount ? 0 : 1];

        return $amount < 0 ? $absoluteAmount.' '.$unit.' ago' : 'in '.$absoluteAmount.' '.$unit;
    }

    private function getPosterAvatarUrl(?User $user): string
    {
        if (!$user instanceof User) {
            return '';
        }

        $userId = (int) $user->getId();
        if (isset($this->posterAvatarUrlByUserId[$userId])) {
            return $this->posterAvatarUrlByUserId[$userId];
        }

        $illustrationUrl = trim((string) ($user->illustrationUrl ?? ''));
        if ('' === $illustrationUrl) {
            $illustrationUrl = trim((string) $this->illustrationRepository->getIllustrationUrl($user));
        }

        if ('' !== $illustrationUrl) {
            $this->posterAvatarUrlByUserId[$userId] = $this->normalizeAvatarUrl($illustrationUrl);

            return $this->posterAvatarUrlByUserId[$userId];
        }

        $this->posterAvatarUrlByUserId[$userId] = '';

        return '';
    }

    private function normalizeAvatarUrl(string $avatarUrl): string
    {
        if (str_contains($avatarUrl, 'w=')) {
            return $avatarUrl;
        }

        return $avatarUrl.(str_contains($avatarUrl, '?') ? '&' : '?').'w=64';
    }

    private function getPosterRole(?User $user, Course $course, ?Session $session, ?CGroup $group): string
    {
        if (!$user instanceof User) {
            return '';
        }

        if ($this->isPosterTeacher($user, $course, $session, $group)) {
            return 'teacher';
        }

        return 'student';
    }

    private function isPosterTeacher(User $user, Course $course, ?Session $session, ?CGroup $group): bool
    {
        if ($group instanceof CGroup) {
            $groupRoles = $this->courseAccessResolver->resolveGroupRoles($user, $course, $group);
            if (\in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_TEACHER, $groupRoles, true)) {
                return true;
            }
        }

        $courseRoles = $this->courseAccessResolver->resolveCourseRoles($user, $course, $session);

        return \in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER, $courseRoles, true)
            || \in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER, $courseRoles, true);
    }

    private function getPosterRoleLabel(string $role): string
    {
        return match ($role) {
            'teacher' => 'Teacher',
            'student' => 'Student',
            default => '',
        };
    }

    private function isReportAvailableForCurrentRequest(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        try {
            $course = $this->getCourse($this->cidReqHelper);
        } catch (Throwable) {
            return false;
        }

        return 1 === (int) $this->getExtraFieldValue('course', (int) $course->getId(), 'allow_forum_report_button');
    }

    private function getExtraFieldValue(string $itemType, int $itemId, string $variable): mixed
    {
        return $this->getForumExtraFieldValue(
            $this->extraFieldValuesRepository,
            $itemType,
            $itemId,
            $variable,
        );
    }

    private function getPostStatusLabel(int $status): string
    {
        return match ($status) {
            CForumPost::STATUS_VALIDATED => 'Validated',
            CForumPost::STATUS_WAITING_MODERATION => 'Waiting for moderation',
            CForumPost::STATUS_REJECTED => 'Rejected',
            default => 'Waiting for moderation',
        };
    }

    private function canReply(CForum $forum, CForumThread $thread): bool
    {
        if ($this->isTeacher($this->security)) {
            return true;
        }

        return $this->isForumOpenForParticipation($forum)
            && (!$forum->isQuestionAnswer() || null === $forum->getForumCategory() || 0 === $forum->getForumCategory()->getLocked())
            && 0 === $forum->getLocked()
            && 0 === $thread->getLocked();
    }

    /**
     * The posts of the thread seen in the current context, whatever their visibility, as
     * CForumThread::$threadReplies counts them for the whole thread.
     */
    private function countContextPosts(CForumThread $thread, Course $course, ?Session $session, bool $includeBaseCourse): int
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.iid)')
            ->from(CForumPost::class, 'p')
            ->andWhere('IDENTITY(p.thread) = :threadId')
            ->setParameter('threadId', (int) $thread->getIid())
        ;
        $this->addPostContextCondition($queryBuilder, 'p', $course, $session, $includeBaseCourse);

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    private function canEditPost(CForumPost $post, CForum $forum, CForumThread $thread, bool $canManage): bool
    {
        if ($canManage) {
            return true;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || $post->getUser()->getId() !== $user->getId()) {
            return false;
        }

        if ($forum->isQuestionAnswer()
            && (ForumQuestionAnswer::hasUnlocked($this->entityManager, $thread, $user) || !$this->isForumOpenForParticipation($forum))
        ) {
            return false;
        }
        $category = $forum->getForumCategory();

        return 1 === (int) ($forum->getAllowEdit() ?? 0)
            && (null === $category || 0 === $category->getLocked())
            && 0 === $forum->getLocked()
            && 0 === $thread->getLocked();
    }
}
