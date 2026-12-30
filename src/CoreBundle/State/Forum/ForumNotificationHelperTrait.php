<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State\Forum;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ForumParticipationSettingsHelper;
use Chamilo\CoreBundle\Helpers\ForumSessionSharingHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Service\Forum\ForumGroupAccess;
use Chamilo\CoreBundle\Service\Forum\ForumQuestionAnswer;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumNotification;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use const ENT_QUOTES;
use const FILTER_VALIDATE_BOOLEAN;

trait ForumNotificationHelperTrait
{
    use ForumCourseSettingHelperTrait;

    private function getCurrentForumUser(Security $security): User
    {
        $user = $security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('A valid user is required.');
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function getRequestedSubscriptionState(array $data, bool $currentState): bool
    {
        if (\array_key_exists('subscribed', $data)) {
            return filter_var($data['subscribed'], FILTER_VALIDATE_BOOLEAN);
        }

        return !$currentState;
    }

    private function isSubscribedToForum(EntityManagerInterface $entityManager, Course $course, User $user, int $forumId): bool
    {
        return null !== $entityManager->getRepository(CForumNotification::class)->findOneBy([
            'cId' => (int) $course->getId(),
            'userId' => (int) $user->getId(),
            'forumId' => $forumId,
        ]);
    }

    private function isSubscribedToThread(EntityManagerInterface $entityManager, Course $course, User $user, int $threadId): bool
    {
        return null !== $entityManager->getRepository(CForumNotification::class)->findOneBy([
            'cId' => (int) $course->getId(),
            'userId' => (int) $user->getId(),
            'threadId' => $threadId,
        ]);
    }

    private function setForumSubscription(
        EntityManagerInterface $entityManager,
        Course $course,
        User $user,
        int $forumId,
        bool $subscribed,
    ): bool {
        $notification = $entityManager->getRepository(CForumNotification::class)->findOneBy([
            'cId' => (int) $course->getId(),
            'userId' => (int) $user->getId(),
            'forumId' => $forumId,
        ]);

        if ($subscribed) {
            if (!$notification instanceof CForumNotification) {
                $notification = (new CForumNotification())
                    ->setCId((int) $course->getId())
                    ->setUserId((int) $user->getId())
                    ->setForumId($forumId)
                ;
                $entityManager->persist($notification);
            }

            return true;
        }

        if ($notification instanceof CForumNotification) {
            $entityManager->remove($notification);
        }

        return false;
    }

    private function setThreadSubscription(
        EntityManagerInterface $entityManager,
        Course $course,
        User $user,
        int $threadId,
        bool $subscribed,
    ): bool {
        $notification = $entityManager->getRepository(CForumNotification::class)->findOneBy([
            'cId' => (int) $course->getId(),
            'userId' => (int) $user->getId(),
            'threadId' => $threadId,
        ]);

        if ($subscribed) {
            if (!$notification instanceof CForumNotification) {
                $notification = (new CForumNotification())
                    ->setCId((int) $course->getId())
                    ->setUserId((int) $user->getId())
                    ->setThreadId($threadId)
                ;
                $entityManager->persist($notification);
            }

            return true;
        }

        if ($notification instanceof CForumNotification) {
            $entityManager->remove($notification);
        }

        return false;
    }

    private function areForumPostNotificationsHidden(EntityManagerInterface $entityManager, Course $course): bool
    {
        return $this->isCourseSettingEnabled($entityManager, $course, 'hide_forum_notifications');
    }

    private function shouldStorePostNotification(EntityManagerInterface $entityManager, Course $course, bool $requestedNotification): bool
    {
        return !$this->areForumPostNotificationsHidden($entityManager, $course) && $requestedNotification;
    }

    private function subscribeUsersToForumNotifications(
        EntityManagerInterface $entityManager,
        Course $course,
        ?Session $session,
        CForum $forum,
    ): int {
        if (!$this->isCourseSettingEnabled($entityManager, $course, 'subscribe_users_to_forum_notifications')) {
            return 0;
        }

        $forumId = (int) $forum->getIid();
        if ($forumId <= 0) {
            return 0;
        }

        $createdCount = 0;
        foreach ($this->getForumAutoSubscriptionUserIds($entityManager, $course, $session) as $userId) {
            if ($this->addForumSubscriptionForUserId($entityManager, $course, $userId, $forumId)) {
                ++$createdCount;
            }
        }

        return $createdCount;
    }

    /**
     * @return int[]
     */
    private function getForumAutoSubscriptionUserIds(
        EntityManagerInterface $entityManager,
        Course $course,
        ?Session $session,
    ): array {
        if ($session instanceof Session && (int) $session->getId() > 0) {
            $rows = $entityManager->createQueryBuilder()
                ->select('IDENTITY(rel.user) AS userId')
                ->from(SessionRelCourseRelUser::class, 'rel')
                ->andWhere('rel.course = :course')
                ->andWhere('rel.session = :session')
                ->andWhere('rel.status = :status')
                ->setParameter('course', (int) $course->getId())
                ->setParameter('session', (int) $session->getId())
                ->setParameter('status', Session::STUDENT)
                ->getQuery()
                ->getScalarResult()
            ;

            return $this->normalizeForumNotificationUserIds(array_column($rows, 'userId'));
        }

        $userIds = [];
        foreach ($course->getStudentSubscriptions() as $subscription) {
            if (!method_exists($subscription, 'getUser')) {
                continue;
            }

            $user = $subscription->getUser();
            if ($user instanceof User) {
                $userIds[] = (int) $user->getId();
            }
        }

        return $this->normalizeForumNotificationUserIds($userIds);
    }

    /**
     * @param array<int, mixed> $userIds
     *
     * @return int[]
     */
    private function normalizeForumNotificationUserIds(array $userIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn (int $userId): bool => $userId > 0,
        )));
    }

    private function addForumSubscriptionForUserId(
        EntityManagerInterface $entityManager,
        Course $course,
        int $userId,
        int $forumId,
    ): bool {
        $notification = $entityManager->getRepository(CForumNotification::class)->findOneBy([
            'cId' => (int) $course->getId(),
            'userId' => $userId,
            'forumId' => $forumId,
        ]);

        if ($notification instanceof CForumNotification) {
            return false;
        }

        $notification = (new CForumNotification())
            ->setCId((int) $course->getId())
            ->setUserId($userId)
            ->setForumId($forumId)
        ;

        $entityManager->persist($notification);

        return true;
    }

    private function sendForumSubscriptionNotifications(
        EntityManagerInterface $entityManager,
        AccessUrlHelper $accessUrlHelper,
        Course $course,
        ?Session $session,
        CForum $forum,
        CForumThread $thread,
        CForumPost $post,
        User $author,
        MessageHelper $messageHelper,
        CidReqHelper $cidReqHelper,
        ForumParticipationSettingsHelper $participationSettings,
        ForumGroupAccess $forumGroupAccess,
        ForumSessionSharingHelper $forumSessionSharing,
    ): int {
        if (!$this->canSendForumNotification($course, $session, $forum, $thread, $post)) {
            return 0;
        }

        // Subscription messages contain an excerpt and an author. For participation-restricted
        // threads, do not broadcast replies to subscribers who may not have participated yet.
        // Keep notifications for the opening question and for ordinary forums.
        if ($forum->isQuestionAnswer()) {
            if (ForumQuestionAnswer::openingPostId($entityManager, $thread) !== $post->getIid()) {
                return 0;
            }
        } elseif ($participationSettings->areRepliesHiddenUntilParticipation($course)) {
            $openingId = $entityManager->createQueryBuilder()
                ->select('p.iid')
                ->from(CForumPost::class, 'p')
                ->andWhere('p.thread = :thread')
                ->andWhere('p.forum = :forum')
                ->andWhere('p.visible = true')
                ->andWhere('(p.status IS NULL OR p.status = :validated)')
                ->setParameter('thread', $thread->getIid())
                ->setParameter('forum', $forum->getIid())
                ->setParameter('validated', CForumPost::STATUS_VALIDATED)
                ->orderBy('p.postDate', 'ASC')
                ->addOrderBy('p.iid', 'ASC')
                ->setMaxResults(1)
                ->getQuery()->getSingleColumnResult()
            ;
            if ([] === $openingId || (int) $openingId[0] !== $post->getIid()) {
                return 0;
            }
        }

        $recipientIds = $this->getForumNotificationRecipientIds($entityManager, $course, $session, $forum, $thread, $author, $forumGroupAccess, $forumSessionSharing);
        if ([] === $recipientIds) {
            return 0;
        }

        $subject = 'New forum post: '.$forum->getTitle().' - '.$thread->getTitle();
        $content = $this->buildForumNotificationContent($accessUrlHelper, $course, $session, $forum, $thread, $post, $author, $cidReqHelper);
        $sentCount = 0;

        foreach ($recipientIds as $recipientId) {
            if (null !== $messageHelper->sendMessageSimple($recipientId, $subject, $content, (int) $author->getId(), false, false)) {
                ++$sentCount;
            }
        }

        return $sentCount;
    }

    private function canSendForumNotification(
        Course $course,
        ?Session $session,
        CForum $forum,
        CForumThread $thread,
        CForumPost $post,
    ): bool {
        if (!$post->getVisible() || CForumPost::STATUS_VALIDATED !== ($post->getStatus() ?? CForumPost::STATUS_VALIDATED)) {
            return false;
        }

        if (!$forum->isVisible($course, $session) || !$thread->isVisible($course, $session)) {
            return false;
        }

        $category = $forum->getForumCategory();
        if ($category instanceof CForumCategory && !$category->isVisible($course, $session)) {
            return false;
        }

        return true;
    }

    /**
     * @return int[]
     */
    private function getForumNotificationRecipientIds(
        EntityManagerInterface $entityManager,
        Course $course,
        ?Session $session,
        CForum $forum,
        CForumThread $thread,
        User $author,
        ForumGroupAccess $forumGroupAccess,
        ForumSessionSharingHelper $forumSessionSharing,
    ): array {
        $recipientIds = [];
        $repository = $entityManager->getRepository(CForumNotification::class);
        $courseId = (int) $course->getId();

        foreach ($repository->findBy(['cId' => $courseId, 'forumId' => $forum->getIid()]) as $notification) {
            if ($notification instanceof CForumNotification) {
                $recipientIds[] = $notification->getUserId();
            }
        }

        foreach ($repository->findBy(['cId' => $courseId, 'threadId' => $thread->getIid()]) as $notification) {
            if ($notification instanceof CForumNotification) {
                $recipientIds[] = $notification->getUserId();
            }
        }

        $authorId = (int) $author->getId();
        $recipientIds = array_values(array_unique(array_map('intval', $recipientIds)));

        // A post made from a session is only seen in that session, also in a thread of the base course
        // that forum.share_forums_in_sessions shows there, whose subscribers can come from the base
        // course or from other sessions.
        if ($session instanceof Session && [] !== $recipientIds) {
            $recipientIds = array_values(array_intersect($recipientIds, $this->getSessionMemberIds($entityManager, $course, $session)));
        }

        // A subscription outlives the enrolment. An open course is read by anyone, so it is left out.
        if (!$session instanceof Session && !$course->isPublic() && Course::OPEN_PLATFORM !== $course->getVisibility() && [] !== $recipientIds) {
            $recipientIds = array_values(array_intersect(
                $recipientIds,
                $this->getCourseMemberIds($entityManager, $course, $forumSessionSharing->isEnabled(), $recipientIds),
            ));
        }

        // The whole course can be subscribed to a group forum, and a user can leave the group.
        if ((int) $forum->getForumOfGroup() > 0 && [] !== $recipientIds) {
            $recipients = array_filter(
                $entityManager->getRepository(User::class)->findBy(['id' => $recipientIds]),
                static fn (User $user): bool => $user->isAdmin() || $forumGroupAccess->canAccessForum($forum, $user),
            );
            $recipientIds = array_map(static fn (User $user): int => (int) $user->getId(), $recipients);
        }

        return array_values(array_filter(
            $recipientIds,
            static fn (int $recipientId): bool => $recipientId > 0 && $recipientId !== $authorId,
        ));
    }

    /**
     * @param int[] $userIds
     *
     * @return int[] the given users who are enrolled in the course, or in one of its sessions when the base course
     *               forums are shown there, and the administrators
     */
    private function getCourseMemberIds(EntityManagerInterface $entityManager, Course $course, bool $includeSessions, array $userIds): array
    {
        $memberIds = [];
        foreach ($includeSessions ? [CourseRelUser::class, SessionRelCourseRelUser::class] : [CourseRelUser::class] as $class) {
            $memberIds = array_merge(
                $memberIds,
                $entityManager->createQueryBuilder()
                    ->select('IDENTITY(rel.user) AS userId')
                    ->from($class, 'rel')
                    ->andWhere('rel.course = :course')
                    ->setParameter('course', (int) $course->getId())
                    ->getQuery()
                    ->getSingleColumnResult()
            );
        }

        foreach ($entityManager->getRepository(User::class)->findBy(['id' => $userIds]) as $user) {
            if ($user->isAdmin()) {
                $memberIds[] = $user->getId();
            }
        }

        return array_map('intval', $memberIds);
    }

    /**
     * @return int[] the users of the course in the session, and the users of the session itself (general coaches, HR managers)
     */
    private function getSessionMemberIds(EntityManagerInterface $entityManager, Course $course, Session $session): array
    {
        $courseUserIds = $entityManager->createQueryBuilder()
            ->select('IDENTITY(rel.user) AS userId')
            ->from(SessionRelCourseRelUser::class, 'rel')
            ->andWhere('rel.course = :course')
            ->andWhere('rel.session = :session')
            ->setParameter('course', (int) $course->getId())
            ->setParameter('session', (int) $session->getId())
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $sessionUserIds = $entityManager->createQueryBuilder()
            ->select('IDENTITY(rel.user) AS userId')
            ->from(SessionRelUser::class, 'rel')
            ->andWhere('rel.session = :session')
            ->setParameter('session', (int) $session->getId())
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', array_merge($courseUserIds, $sessionUserIds));
    }

    private function buildForumNotificationContent(
        AccessUrlHelper $accessUrlHelper,
        Course $course,
        ?Session $session,
        CForum $forum,
        CForumThread $thread,
        CForumPost $post,
        User $author,
        CidReqHelper $cidReqHelper,
    ): string {
        $postText = trim(strip_tags((string) $post->getPostText()));
        if (mb_strlen($postText) > 100) {
            $postText = mb_substr($postText, 0, 100).'...';
        }

        $threadUrl = $this->buildForumThreadUrl($accessUrlHelper, $course, $session, $forum, $thread, $cidReqHelper);
        $authorName = htmlspecialchars($author->getFullName(), ENT_QUOTES, 'UTF-8');
        $forumTitle = htmlspecialchars($forum->getTitle(), ENT_QUOTES, 'UTF-8');
        $threadTitle = htmlspecialchars($thread->getTitle(), ENT_QUOTES, 'UTF-8');
        $safeText = htmlspecialchars($postText, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($threadUrl, ENT_QUOTES, 'UTF-8');

        return \sprintf(
            '%s posted a new message in forum "%s", thread "%s".<br><br>%s<br><br><a href="%s">%s</a>',
            $authorName,
            $forumTitle,
            $threadTitle,
            $safeText,
            $safeUrl,
            $safeUrl,
        );
    }

    private function buildForumThreadUrl(
        AccessUrlHelper $accessUrlHelper,
        Course $course,
        ?Session $session,
        CForum $forum,
        CForumThread $thread,
        CidReqHelper $cidReqHelper,
    ): string {
        $parentNodeId = $forum->getResourceNode()?->getParent()?->getId() ?? $forum->getResourceNode()?->getId() ?? 0;
        $query = http_build_query([
            'cid' => $course->getId(),
            'sid' => $session?->getId() ?? 0,
            'gid' => (int) ($cidReqHelper->getGroupId() ?? 0),
        ]);

        return $accessUrlHelper->getCurrentBaseUrl().'resources/forum/'.$parentNodeId.'/forum/'.$forum->getIid().'/thread/'.$thread->getIid().'?'.$query;
    }
}
