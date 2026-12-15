<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Forum;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Forum\ForumThreadGrading;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Service\Forum\ForumQuestionAnswer;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CForumThreadQualify;
use Chamilo\CourseBundle\Entity\CForumThreadQualifyLog;
use Chamilo\CourseBundle\Repository\CForumAttachmentRepository;
use Chamilo\CourseBundle\Repository\CForumThreadRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<ForumThreadGrading>
 */
final class ForumThreadGradingProvider implements ProviderInterface
{
    use ForumGradebookGuardTrait;
    use ForumStateHelperTrait;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $entityManager,
        private readonly CForumThreadRepository $threadRepository,
        private readonly GradebookLinkManager $gradebookLinkManager,
        private readonly Security $security,
        private readonly CidReqHelper $cidReqHelper,
        private readonly IsAllowedToEditHelper $isAllowedToEditHelper,
        private readonly CForumAttachmentRepository $attachmentRepository,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ForumThreadGrading
    {
        $request = $this->requestStack->getCurrentRequest();
        $threadId = $this->resolveThreadId($uriVariables, $request);
        if (null === $request) {
            return ForumThreadGrading::fromArray($threadId, []);
        }

        $thread = $this->threadRepository->find($threadId);
        if (!$thread instanceof CForumThread) {
            throw new NotFoundHttpException('Forum thread not found.');
        }

        $forum = $thread->getForum();
        if (!$forum instanceof CForum) {
            throw new NotFoundHttpException('Forum not found.');
        }

        $course = $this->getCourse($this->cidReqHelper);
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $this->gradebookLinkManager->assertSessionBelongsToCourse($course, $session);
        // A thread is only graded from the context (base course or one session) it belongs to
        if (!$this->isThreadInCurrentContext($thread, $course, $session)) {
            throw new NotFoundHttpException('Forum thread not found.');
        }
        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof User) {
            throw new AccessDeniedHttpException('A valid user is required.');
        }

        $canManage = $this->isAllowedToEditHelper->check(coach: true);
        $canPeerGrade = $this->canPeerGradeThread($thread, $forum, $course, $session, $currentUser);
        if (!$canManage && !$canPeerGrade) {
            throw new AccessDeniedHttpException('You are not allowed to grade this forum thread.');
        }

        $link = $this->gradebookLinkManager->findLink($course, $session, GradebookLinkResourceResolver::LINK_FORUM_THREAD, (int) $thread->getIid());
        $students = $this->getThreadStudents($thread, $course, $session, $canManage, $currentUser);

        $participant = null;
        $participantId = $request->query->getInt('userId');
        if ($participantId > 0) {
            // Only a learner of the list above, which already leaves out who the current user may not grade
            if (!\in_array($participantId, array_column($students, 'userId'), true)) {
                throw new NotFoundHttpException('This user did not post in this forum thread.');
            }
            $participant = $this->getParticipant($thread, $course, $session, $participantId, $canManage);
        }

        return ForumThreadGrading::fromArray($threadId, [
            'enabled' => null !== $link || $thread->getThreadQualifyMax() > 0,
            'categoryId' => $link?->getCategory()->getId(),
            'title' => $thread->getThreadTitleQualify() ?: $thread->getTitle(),
            'maxScore' => $thread->getThreadQualifyMax(),
            'weight' => $thread->getThreadWeight(),
            'peerQualify' => $thread->isThreadPeerQualify(),
            'canManage' => $canManage,
            'canPeerGrade' => $canPeerGrade,
            'categories' => $canManage ? $this->getGradebookCategories($course, $session) : [],
            'students' => $students,
            'participant' => $participant,
        ]);
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private function resolveThreadId(array $uriVariables, ?Request $request): int
    {
        $threadId = $uriVariables['threadId'] ?? $request?->attributes->get('threadId');

        if (is_numeric($threadId)) {
            return (int) $threadId;
        }

        return 0;
    }

    private function canPeerGradeThread(
        CForumThread $thread,
        CForum $forum,
        Course $course,
        ?Session $session,
        User $currentUser,
    ): bool {
        if ($forum->isQuestionAnswer() && (
            null === $thread->getResourceNode()
            || !$this->security->isGranted('VIEW', $thread->getResourceNode())
            || !ForumQuestionAnswer::hasUnlocked($this->entityManager, $thread, $currentUser)
        )) {
            return false;
        }
        if (!$thread->isThreadPeerQualify() || $thread->getThreadQualifyMax() <= 0) {
            return false;
        }

        // Peer graders must be able to see the thread, including its group.
        if (null === $thread->getResourceNode() || !$this->security->isGranted('VIEW', $thread->getResourceNode())) {
            return false;
        }

        if (!$this->isStudentSubscribed($currentUser, $course, $session)) {
            return false;
        }

        if (!$this->isForumResourceVisible($forum, $course, $session)) {
            return false;
        }

        if (!$this->isForumResourceVisible($thread, $course, $session)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getGradebookCategories(Course $course, ?Session $session): array
    {
        return array_map(
            static fn (array $option): array => [
                'id' => $option['value'],
                'title' => $option['label'],
            ],
            $this->gradebookLinkManager->getCategoryOptions($course, $session),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getThreadStudents(
        CForumThread $thread,
        Course $course,
        ?Session $session,
        bool $canManage,
        User $currentUser,
    ): array {
        $users = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->innerJoin(CForumPost::class, 'p', Join::ON, 'p.user = u')
            ->andWhere('IDENTITY(p.thread) = :threadId')
            ->setParameter('threadId', $thread->getIid(), Types::INTEGER)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $students = [];
        foreach ($users as $user) {
            if (!$user instanceof User || !$this->isStudentSubscribed($user, $course, $session)) {
                continue;
            }

            if (!$canManage && $user->getId() === $currentUser->getId()) {
                continue;
            }

            $qualification = $this->findLatestQualification($thread, $user, $canManage ? null : $currentUser);
            $score = $qualification instanceof CForumThreadQualify ? $qualification->getQualify() : null;
            $students[] = [
                'userId' => $user->getId(),
                'fullName' => $user->getFullName(),
                'username' => $user->getUsername(),
                'score' => $score,
                'qualified' => null !== $score,
                'history' => $canManage ? $this->getScoreHistory($thread, $user) : [],
            ];
        }

        return $students;
    }

    /**
     * The posts of one learner in the thread, with the counts the 1.11 grading page compared them
     * to. Only the people who moderate the forum see the posts still waiting for approval.
     *
     * @return array<string, mixed>
     */
    private function getParticipant(CForumThread $thread, Course $course, ?Session $session, int $userId, bool $canManage): array
    {
        $postsQuery = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(CForumPost::class, 'p')
            ->andWhere('IDENTITY(p.thread) = :threadId')
            ->setParameter('threadId', (int) $thread->getIid())
            ->orderBy('p.postDate', 'ASC')
        ;
        if (!$canManage) {
            $postsQuery->andWhere('p.visible = true');
        }

        // The teacher removes a post from here as from the thread, unless the gradebook locked it
        $canDelete = $canManage && !$this->isForumThreadLockedByGradebook($this->gradebookLinkManager, $course, $session, $thread);
        $threadPostCount = 0;
        $posts = [];
        foreach ($postsQuery->getQuery()->getResult() as $post) {
            if (!$post instanceof CForumPost) {
                continue;
            }

            $threadPostCount++;
            if ($post->getUser()->getId() !== $userId) {
                continue;
            }

            $attachments = [];
            foreach ($post->getAttachments() as $attachment) {
                $attachments[] = [
                    'iid' => $attachment->getIid(),
                    'filename' => $attachment->getFilename(),
                    'downloadUrl' => $this->attachmentRepository->getResourceFileDownloadUrl($attachment),
                ];
            }

            $posts[] = [
                'iid' => $post->getIid(),
                'title' => $post->getTitle(),
                'text' => $post->getPostText(),
                'date' => $post->getPostDate()?->format(DateTimeInterface::ATOM),
                'visible' => (bool) $post->getVisible(),
                'canDelete' => $canDelete,
                'attachments' => $attachments,
            ];
        }

        return [
            'userId' => $userId,
            'threadTitle' => $thread->getTitle(),
            'courseUserCount' => $this->countCourseUsers($course, $session),
            'threadPostCount' => $threadPostCount,
            'userPostCount' => \count($posts),
            'postShare' => $threadPostCount > 0 ? (int) round(\count($posts) / $threadPostCount * 100) : 0,
            'posts' => $posts,
        ];
    }

    private function countCourseUsers(Course $course, ?Session $session): int
    {
        if ($session instanceof Session) {
            return $this->entityManager->getRepository(SessionRelCourseRelUser::class)->count([
                'course' => $course,
                'session' => $session,
            ]);
        }

        return $this->entityManager->getRepository(CourseRelUser::class)->count(['course' => $course]);
    }

    private function findLatestQualification(
        CForumThread $thread,
        User $user,
        ?User $qualifyUser,
    ): ?CForumThreadQualify {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('q')
            ->from(CForumThreadQualify::class, 'q')
            ->andWhere('IDENTITY(q.thread) = :threadId')
            ->andWhere('IDENTITY(q.user) = :userId')
            ->setParameter('threadId', $thread->getIid(), Types::INTEGER)
            ->setParameter('userId', $user->getId(), Types::INTEGER)
            ->orderBy('q.qualifyTime', 'DESC')
            ->setMaxResults(1)
        ;

        if ($qualifyUser instanceof User) {
            $queryBuilder
                ->andWhere('IDENTITY(q.qualifyUser) = :qualifyUserId')
                ->setParameter('qualifyUserId', $qualifyUser->getId(), Types::INTEGER)
            ;
        }

        $qualification = $queryBuilder->getQuery()->getOneOrNullResult();

        return $qualification instanceof CForumThreadQualify ? $qualification : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getScoreHistory(CForumThread $thread, User $user): array
    {
        $logs = $this->entityManager->createQueryBuilder()
            ->select('l')
            ->from(CForumThreadQualifyLog::class, 'l')
            ->andWhere('l.threadId = :threadId')
            ->andWhere('l.userId = :userId')
            ->setParameter('threadId', $thread->getIid(), Types::INTEGER)
            ->setParameter('userId', $user->getId(), Types::INTEGER)
            ->orderBy('l.qualifyTime', 'DESC')
            ->setMaxResults(20)
            ->getQuery()
            ->getResult()
        ;

        $history = [];
        foreach ($logs as $log) {
            if (!$log instanceof CForumThreadQualifyLog) {
                continue;
            }

            $qualifyUser = null !== $log->getQualifyUserId()
                ? $this->entityManager->getRepository(User::class)->find($log->getQualifyUserId())
                : null;

            $history[] = [
                'score' => $log->getQualify(),
                'qualifyUserId' => $log->getQualifyUserId(),
                'qualifyUserName' => $qualifyUser instanceof User ? $qualifyUser->getFullName() : '',
                'date' => $log->getQualifyTime() instanceof DateTimeInterface
                    ? $log->getQualifyTime()->format(DateTimeInterface::ATOM)
                    : null,
            ];
        }

        return $history;
    }

    private function isStudentSubscribed(User $user, Course $course, ?Session $session): bool
    {
        if ($session instanceof Session) {
            return null !== $this->entityManager->getRepository(SessionRelCourseRelUser::class)->findOneBy([
                'user' => $user,
                'course' => $course,
                'session' => $session,
                'status' => Session::STUDENT,
            ]);
        }

        return null !== $this->entityManager->getRepository(CourseRelUser::class)->findOneBy([
            'user' => $user,
            'course' => $course,
            'status' => CourseRelUser::STUDENT,
        ]);
    }
}
