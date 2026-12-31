<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseList;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ExerciseScoreVisibilityHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProviderInterface<ExerciseList>
 */
final readonly class ExerciseListProvider implements ProviderInterface
{
    private const VISIBILITY_PUBLISHED = 2;
    private const LP_ITEM_TYPE_QUIZ = 'quiz';
    private const LP_READ_ONLY_MESSAGE = 'This exercise has been included in a learning path, so it cannot be accessed by students directly from here. If you want to put the same exercise available through the exercises tool, please make a copy of the current exercise using the copy icon.';

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private Security $security,
        private SettingsManager $settingsManager,
        private GradebookLinkManager $gradebookLinkManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private UserHelper $userHelper,
        private ExerciseScoreVisibilityHelper $exerciseScoreVisibilityHelper,
        private SettingsCourseManager $courseSettings,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseList
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $canManage = $this->isAllowedToEditHelper->check(coach: true);
        $canCreate = $canManage;

        if (!$canManage && !$this->canViewExercises()) {
            throw new AccessDeniedHttpException('You are not allowed to view exercises in this context.');
        }

        $items = $this->getItems($request, $course, $session, $canManage);

        $response = new ExerciseList();
        $response->items = $items;
        $response->categories = $this->getCategories($course);
        $response->settings = $this->getSettings($course);
        $response->totalItems = \count($items);
        $response->canManage = $canManage;
        $response->canCreate = $canCreate;
        $response->usesLegacyActions = false;

        return $response;
    }

    private function canViewExercises(): bool
    {
        return $this->security->isGranted('ROLE_CURRENT_COURSE_STUDENT')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_STUDENT')
            || $this->userHelper->isTeacherOfCurrentCourse();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getItems(Request $request, Course $course, ?Session $session, bool $canManage): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('quiz')
            ->addSelect('category')
            ->addSelect('links.visibility AS linkVisibility')
            ->from(CQuiz::class, 'quiz')
            ->leftJoin('quiz.quizCategory', 'category')
            ->innerJoin('quiz.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->orderBy('quiz.title', 'ASC')
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('(IDENTITY(links.session) = :sessionId OR links.session IS NULL)')
                // The link of the session replaces the one of the base course, as the runtime reads it
                ->andWhere('links.session IS NOT NULL OR NOT EXISTS (
                    SELECT 1 FROM '.ResourceLink::class.' ownLink
                    WHERE ownLink.resourceNode = node
                    AND IDENTITY(ownLink.course) = :courseId
                    AND IDENTITY(ownLink.session) = :sessionId
                    AND ownLink.deletedAt IS NULL
                    AND ownLink.endVisibilityAt IS NULL
                )')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('links.session IS NULL');
        }

        $search = trim((string) $request->query->get('search', ''));
        if ('' !== $search) {
            $queryBuilder
                ->andWhere('LOWER(quiz.title) LIKE :search OR LOWER(quiz.description) LIKE :search')
                ->setParameter('search', '%'.mb_strtolower($search).'%', Types::STRING)
            ;
        }

        $categoryId = $request->query->getInt('categoryId');
        if ($categoryId > 0) {
            $queryBuilder
                ->andWhere('IDENTITY(quiz.quizCategory) = :categoryId')
                ->setParameter('categoryId', $categoryId, Types::INTEGER)
            ;
        }

        if (!$canManage) {
            $now = new DateTimeImmutable();
            $queryBuilder
                ->andWhere('links.visibility = :visibility')
                ->andWhere('quiz.startTime IS NULL OR quiz.startTime <= :now')
                ->andWhere('quiz.endTime IS NULL OR quiz.endTime >= :now')
                ->setParameter('visibility', self::VISIBILITY_PUBLISHED, Types::INTEGER)
                ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ;
        }

        $rows = $queryBuilder->getQuery()->getResult();
        $quizzes = [];
        $linkVisibilityByQuiz = [];

        foreach ($rows as $row) {
            $quiz = null;
            $linkVisibility = self::VISIBILITY_PUBLISHED;

            if ($row instanceof CQuiz) {
                $quiz = $row;
            } elseif (\is_array($row)) {
                $candidate = $row[0] ?? $row['quiz'] ?? null;
                if ($candidate instanceof CQuiz) {
                    $quiz = $candidate;
                }

                if (isset($row['linkVisibility'])) {
                    $linkVisibility = (int) $row['linkVisibility'];
                }
            }

            if (!$quiz instanceof CQuiz || null === $quiz->getIid()) {
                continue;
            }

            $quizId = (int) $quiz->getIid();
            $quizzes[$quizId] = $quiz;
            $linkVisibilityByQuiz[$quizId] = $linkVisibility;
        }

        $quizIds = array_keys($quizzes);
        $questionCounts = $this->getQuestionCounts($quizIds);
        $attemptCounts = $this->getAttemptCounts($quizIds, $course, $session);
        $learningPathUsage = $this->getLearningPathUsage($quizIds);
        $latestAttempts = $canManage ? [] : $this->getLatestAttempts($quizIds, $course, $session);
        $finishedAttemptCounts = $canManage ? [] : $this->getCurrentUserFinishedAttemptCounts($quizIds, $course, $session);
        $forceEditLearningPathExercises = $this->isSettingEnabled('lp.force_edit_exercise_in_lp');
        $items = [];

        foreach ($quizzes as $quizId => $quiz) {
            $isLinkedToLearningPath = 0 < ($learningPathUsage[$quizId]['count'] ?? 0);
            if (!$canManage && $isLinkedToLearningPath) {
                continue;
            }

            $visible = self::VISIBILITY_PUBLISHED === ($linkVisibilityByQuiz[$quizId] ?? self::VISIBILITY_PUBLISHED);
            $items[] = $this->normalizeQuiz(
                $quiz,
                $visible,
                $questionCounts[$quizId] ?? 0,
                $attemptCounts[$quizId] ?? 0,
                $canManage,
                $course,
                $session,
                $latestAttempts[$quizId] ?? null,
                $finishedAttemptCounts[$quizId] ?? 0,
                $isLinkedToLearningPath,
                $forceEditLearningPathExercises,
                (int) ($learningPathUsage[$quizId]['count'] ?? 0),
            );
        }

        return $items;
    }

    /**
     * @param array<int, int> $quizIds
     *
     * @return array<int, array{count: int}>
     */
    private function getLearningPathUsage(array $quizIds): array
    {
        if ([] === $quizIds) {
            return [];
        }

        $exerciseIds = array_map(static fn (int $quizId): string => (string) $quizId, $quizIds);
        $rows = $this->entityManager->createQueryBuilder()
            ->select('lpItem.path AS exercisePath')
            ->addSelect('lpItem.ref AS exerciseRef')
            ->addSelect('COUNT(lpItem.iid) AS itemCount')
            ->from(CLpItem::class, 'lpItem')
            ->andWhere('lpItem.itemType = :itemType')
            ->andWhere('lpItem.path IN (:exerciseIds) OR lpItem.ref IN (:exerciseIds)')
            ->setParameter('itemType', self::LP_ITEM_TYPE_QUIZ, Types::STRING)
            ->setParameter('exerciseIds', $exerciseIds, ArrayParameterType::STRING)
            ->groupBy('lpItem.path')
            ->addGroupBy('lpItem.ref')
            ->getQuery()
            ->getArrayResult()
        ;

        $usage = [];
        foreach ($rows as $row) {
            $exerciseId = (int) ($row['exercisePath'] ?: $row['exerciseRef']);
            if ($exerciseId <= 0) {
                continue;
            }

            $usage[$exerciseId] = [
                'count' => ($usage[$exerciseId]['count'] ?? 0) + (int) $row['itemCount'],
            ];
        }

        return $usage;
    }

    /**
     * @param array<int, int> $quizIds
     *
     * @return array<int, int>
     */
    private function getQuestionCounts(array $quizIds): array
    {
        if ([] === $quizIds) {
            return [];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(relQuestion.quiz) AS quizId')
            ->addSelect('COUNT(relQuestion.iid) AS questionCount')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) IN (:quizIds)')
            ->setParameter('quizIds', $quizIds, ArrayParameterType::INTEGER)
            ->groupBy('relQuestion.quiz')
            ->getQuery()
            ->getArrayResult()
        ;

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['quizId']] = (int) $row['questionCount'];
        }

        return $counts;
    }

    /**
     * @param array<int, int> $quizIds
     *
     * @return array<int, int>
     */
    private function getAttemptCounts(array $quizIds, Course $course, ?Session $session): array
    {
        if ([] === $quizIds) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(attempt.quiz) AS quizId')
            ->addSelect('COUNT(attempt.exeId) AS attemptCount')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('IDENTITY(attempt.quiz) IN (:quizIds)')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->setParameter('quizIds', $quizIds, ArrayParameterType::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->groupBy('attempt.quiz')
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(attempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('attempt.session IS NULL');
        }

        $rows = $queryBuilder->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['quizId']] = (int) $row['attemptCount'];
        }

        return $counts;
    }

    /**
     * Finished attempts of the current user made from the exercise tool, counted as the exercise
     * page counts them.
     *
     * @param array<int, int> $quizIds
     *
     * @return array<int, int>
     */
    private function getCurrentUserFinishedAttemptCounts(array $quizIds, Course $course, ?Session $session): array
    {
        if ([] === $quizIds) {
            return [];
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(attempt.quiz) AS quizId')
            ->addSelect('COUNT(attempt.exeId) AS attemptCount')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('IDENTITY(attempt.quiz) IN (:quizIds)')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->andWhere('IDENTITY(attempt.user) = :userId')
            ->andWhere("(attempt.status = '' OR attempt.status = 'completed')")
            ->andWhere('attempt.origLpId = 0')
            ->andWhere('attempt.origLpItemId = 0')
            ->setParameter('quizIds', $quizIds, ArrayParameterType::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $user->getId(), Types::INTEGER)
            ->groupBy('attempt.quiz')
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(attempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('attempt.session IS NULL');
        }

        $counts = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $row) {
            $counts[(int) $row['quizId']] = (int) $row['attemptCount'];
        }

        return $counts;
    }

    /**
     * @param array<int, int> $quizIds
     *
     * @return array<int, TrackEExercise>
     */
    private function getLatestAttempts(array $quizIds, Course $course, ?Session $session): array
    {
        if ([] === $quizIds) {
            return [];
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('attempt')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('IDENTITY(attempt.quiz) IN (:quizIds)')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->andWhere('IDENTITY(attempt.user) = :userId')
            ->setParameter('quizIds', $quizIds, ArrayParameterType::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $user->getId(), Types::INTEGER)
            ->orderBy('attempt.exeDate', 'DESC')
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(attempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('attempt.session IS NULL');
        }

        $attempts = $queryBuilder->getQuery()->getResult();
        $latestAttempts = [];

        foreach ($attempts as $attempt) {
            if (!$attempt instanceof TrackEExercise) {
                continue;
            }

            $quiz = $attempt->getQuiz();
            if (!$quiz instanceof CQuiz || null === $quiz->getIid()) {
                continue;
            }

            $quizId = (int) $quiz->getIid();
            if (!isset($latestAttempts[$quizId])) {
                $latestAttempts[$quizId] = $attempt;
            }
        }

        return $latestAttempts;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCategories(Course $course): array
    {
        if (!$this->isSettingEnabled('exercise.allow_exercise_categories')) {
            return [];
        }

        $categories = $this->entityManager->createQueryBuilder()
            ->select('category')
            ->from(CQuizCategory::class, 'category')
            ->andWhere('IDENTITY(category.course) = :courseId')
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->orderBy('category.position', 'ASC')
            ->addOrderBy('category.title', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $items = [];
        foreach ($categories as $category) {
            if (!$category instanceof CQuizCategory || null === $category->getId()) {
                continue;
            }

            $items[] = [
                'id' => (int) $category->getId(),
                'title' => $category->getTitle(),
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSettings(Course $course): array
    {
        return [
            'allowExerciseCategories' => $this->isSettingEnabled('exercise.allow_exercise_categories'),
            'disableCleanResultsForTeachers' => $this->isSettingEnabled('exercise.disable_clean_exercise_results_for_teachers'),
            'disableNewAttempts' => $this->isSettingEnabled('exercise.exercises_disable_new_attempts'),
            'hideAttemptsTableOnStartPage' => $this->isSettingEnabled('exercise.quiz_hide_attempts_table_on_start_page'),
            'limitTeacherAccess' => $this->isSettingEnabled('exercise.limit_exercise_teacher_access'),
            'exerciseGeneratorEnabled' => $this->isCourseSettingEnabled($course, 'exercise_generator'),
            'canCleanAllResults' => $this->canCleanResults(),
            'showPendingExerciseAttempts' => $this->isSettingEnabled('exercise.my_courses_show_pending_exercise_attempts'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeQuiz(
        CQuiz $quiz,
        bool $visible,
        int $questionCount,
        int $attemptCount,
        bool $canManage,
        Course $course,
        ?Session $session,
        ?TrackEExercise $latestAttempt = null,
        int $finishedAttemptCount = 0,
        bool $isLinkedToLearningPath = false,
        bool $forceEditLearningPathExercises = false,
        int $learningPathUsageCount = 0,
    ): array {
        $category = $quiz->getQuizCategory();
        $startTime = $quiz->getStartTime();
        $endTime = $quiz->getEndTime();
        $availabilityStatus = $this->getAvailabilityStatus($startTime, $endTime);
        $canRunRestrictedActions = $this->canRunRestrictedActions();
        $canCleanResults = $this->canCleanResults();
        $isGradebookLocked = $this->gradebookLinkManager->isResourceLocked($course, $session, GradebookLinkResourceResolver::LINK_EXERCISE, (int) $quiz->getIid());
        $isLimitTeacherAccess = $this->isSettingEnabled('exercise.limit_exercise_teacher_access');
        $isReadOnlyFromLearningPath = $isLinkedToLearningPath && !$forceEditLearningPathExercises;

        return [
            'iid' => (int) $quiz->getIid(),
            'title' => $quiz->getTitle(),
            'description' => api_get_filtered_multilingual_HTML_string((string) $quiz->getDescription()),
            'categoryId' => null !== $category && null !== $category->getId() ? (int) $category->getId() : 0,
            'categoryTitle' => null !== $category ? $category->getTitle() : '',
            'visible' => $visible,
            'availabilityStatus' => $availabilityStatus,
            'startTime' => $this->formatDate($startTime),
            'endTime' => $this->formatDate($endTime),
            'duration' => $quiz->getDuration(),
            'maxAttempt' => $quiz->getMaxAttempt(),
            'passPercentage' => $quiz->getPassPercentage(),
            'questionCount' => $questionCount,
            'attemptCount' => $attemptCount,
            'latestAttempt' => $this->normalizeLatestAttempt($latestAttempt, $quiz, $finishedAttemptCount),
            'isLinkedToLearningPath' => $isLinkedToLearningPath,
            'isReadOnlyFromLearningPath' => $isReadOnlyFromLearningPath,
            'learningPathUsageCount' => $learningPathUsageCount,
            'learningPathReadOnlyMessage' => $isLinkedToLearningPath ? self::LP_READ_ONLY_MESSAGE : '',
            'canOpen' => $visible || $canManage,
            'canOverview' => $visible || $canManage,
            'canEdit' => $canManage,
            'autoLaunch' => $quiz->isAutoLaunch(),
            'isGradebookLocked' => $isGradebookLocked,
            'canConfigure' => $canManage && (!$isLimitTeacherAccess || $this->security->isGranted('ROLE_ADMIN')),
            'canReport' => $canManage && (!$isLimitTeacherAccess || $this->security->isGranted('ROLE_ADMIN')),
            'canExport' => $canManage && $canRunRestrictedActions,
            'canCopy' => $canManage,
            'canLinkQuestions' => $canManage && 1 !== (int) $quiz->getFeedbackType(),
            'canDelete' => $canManage && $canRunRestrictedActions && !$isGradebookLocked,
            'canDeleteDisabled' => $canManage && $canRunRestrictedActions && $isGradebookLocked,
            'canCleanResults' => $canManage && $canCleanResults && !$isGradebookLocked,
            'canCleanResultsDisabled' => $canManage && $canCleanResults && $isGradebookLocked,
            'canToggleAutoLaunch' => $canManage,
            'canToggleVisibility' => $canManage && $canRunRestrictedActions && !$isLinkedToLearningPath,
            'canToggleVisibilityDisabled' => $canManage && $canRunRestrictedActions && $isLinkedToLearningPath,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeLatestAttempt(?TrackEExercise $attempt, CQuiz $quiz, int $finishedAttemptCount): ?array
    {
        if (null === $attempt) {
            return null;
        }

        // Same rule as the exercise page: a score its results mode hides must not reach the list, not even the API
        if (!$this->exerciseScoreVisibilityHelper->isScoreVisible($quiz, $finishedAttemptCount)) {
            return [
                'id' => $attempt->getExeId(),
                'scoreHidden' => true,
                'date' => $this->formatDate($attempt->getExeDate()),
                'status' => $attempt->getStatus(),
            ];
        }

        $maxScore = $attempt->getMaxScore();
        $score = $attempt->getScore();
        $percentage = 0.0;

        if ($maxScore > 0.0) {
            $percentage = ($score * 100) / $maxScore;
        }

        return [
            'id' => $attempt->getExeId(),
            'scoreHidden' => false,
            'score' => $score,
            'maxScore' => $maxScore,
            'percentage' => $percentage,
            'date' => $this->formatDate($attempt->getExeDate()),
            'status' => $attempt->getStatus(),
        ];
    }

    private function getAvailabilityStatus(?DateTimeInterface $startTime, ?DateTimeInterface $endTime): string
    {
        $now = new DateTimeImmutable();

        if (null !== $startTime && $startTime > $now) {
            return 'not_started';
        }

        if (null !== $endTime && $endTime < $now) {
            return 'closed';
        }

        return 'open';
    }

    private function canRunRestrictedActions(): bool
    {
        if (!$this->isSettingEnabled('exercise.limit_exercise_teacher_access')) {
            return true;
        }

        return $this->security->isGranted('ROLE_ADMIN');
    }

    private function canCleanResults(): bool
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        return !$this->isSettingEnabled('exercise.limit_exercise_teacher_access')
            && !$this->isSettingEnabled('exercise.disable_clean_exercise_results_for_teachers');
    }

    private function formatDate(?DateTimeInterface $date): ?string
    {
        if (null === $date) {
            return null;
        }

        return $date->format(DateTimeInterface::ATOM);
    }

    private function isCourseSettingEnabled(Course $course, string $name): bool
    {
        $value = $this->courseSettings->getSettingOfCourse((int) $course->getId(), $name);

        return \in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    private function isSettingEnabled(string $name): bool
    {
        return 'true' === $this->settingsManager->getSetting($name, true);
    }
}
