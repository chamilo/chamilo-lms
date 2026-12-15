<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseRuntime;
use Chamilo\CoreBundle\Entity\AttemptFile;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ExerciseDraggableAnswerHelper;
use Chamilo\CoreBundle\Helpers\ExerciseLearnpathVisibilityHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\TrackEExerciseRepository;
use Chamilo\CoreBundle\Service\Exercise\SelectWordsQuestion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestionOption;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CGlossaryRepository;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PREG_OFFSET_CAPTURE;

/**
 * Runtime data provider for the Vue exercise player foundation.
 *
 * This provider intentionally exposes only the data required to render the attempt UI.
 * Correct answers, scores per answer and feedback comments remain hidden for learners.
 * Submission, scoring and tracking are handled by the runtime processors.
 *
 * @implements ProviderInterface<ExerciseRuntime>
 */
final readonly class ExerciseRuntimeProvider implements ProviderInterface
{
    private const VISIBILITY_PUBLISHED = 2;
    private const LP_ITEM_TYPE_QUIZ = 'quiz';
    private const STATUS_INCOMPLETE = 'incomplete';
    private const UNIQUE_TYPES = [1, 10, 17, 21];
    private const MULTIPLE_TYPES = [2, 9, 14];
    private const TRUE_FALSE_TYPES = [11, 12, 22];
    private const FILL_BLANK_TYPES = [3, 27];
    private const MATCHING_TYPES = [4, 19, 24, 25];
    private const DRAGGABLE_TYPES = [18];
    private const DROPDOWN_TYPES = [28, 29];
    private const CALCULATED_TYPES = [16];
    private const FREE_ANSWER_TYPES = [5];
    private const ORAL_EXPRESSION_TYPES = [13];
    private const UPLOAD_ANSWER_TYPES = [23];
    private const ONLYOFFICE_TYPES = [30];
    private const ANSWER_IN_OFFICE_DOC = 30;
    private const ANNOTATION_TYPES = [20];
    private const HOTSPOT_TYPES = [6, 8, 26];
    private const MEDIA_QUESTION = 15;
    private const PAGE_BREAK = 31;
    private const QUESTION_SELECTION_RANDOM = 2;
    private const QUESTION_SELECTION_CATEGORIES_ORDERED_QUESTIONS_ORDERED = 3;
    private const QUESTION_SELECTION_CATEGORIES_RANDOM_QUESTIONS_RANDOM = 6;
    private const STRUCTURAL_CONTENT_TYPES = [self::MEDIA_QUESTION, self::PAGE_BREAK];
    private const LEGACY_RUNTIME_REASON_UNSUPPORTED_QUESTION = 'This exercise contains a question type that requires a different test player.';

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private StudentViewHelper $studentViewHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private CQuizQuestionRepository $questionRepository,
        private CGlossaryRepository $glossaryRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private UserHelper $userHelper,
        private ExerciseLearnpathVisibilityHelper $exerciseLearnpathVisibilityHelper,
        private TrackEExerciseRepository $trackEExerciseRepository,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseRuntime
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $canManagePermission = $this->userHelper->isTeacherOfCurrentCourse();
        $runsAsLearner = !$canManagePermission || $this->isLearnerRuntimeRequest($request);
        $canManage = $canManagePermission && !$runsAsLearner;

        if (!$canManagePermission && !$this->canViewExercises()) {
            throw new AccessDeniedHttpException('You are not allowed to open this exercise.');
        }

        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : 0;
        if ($exerciseId <= 0) {
            throw new BadRequestHttpException('A valid exercise id is required.');
        }

        $quiz = $this->getExerciseFromCurrentContext($exerciseId, $course, $session, $canManagePermission);
        $attempt = $this->getRuntimeAttempt($request, $quiz, $course, $session, !$runsAsLearner);
        $attemptQuestionIds = $attempt instanceof TrackEExercise ? $this->parseQuestionIds((string) $attempt->getDataTracking()) : null;
        $questions = $this->getRuntimeQuestions($operation, $quiz, $course, $session, $canManage, $attemptQuestionIds, $attempt);
        $runtimePages = $this->buildRuntimePages($quiz, $questions);
        $settings = $this->getRuntimeSettings($quiz, $course, $session);
        $legacyRuntimeReasons = $this->getLegacyRuntimeReasons($quiz);
        $settings['runtimePages'] = $runtimePages['pages'];
        $settings['usesStructuralPages'] = $runtimePages['usesStructuralPages'];
        $settings['forceGroupedByMedia'] = $runtimePages['forceGroupedByMedia'];
        $settings['effectiveOneQuestionPerPage'] = $runtimePages['effectiveOneQuestionPerPage'];
        $settings['requiresLegacyRuntime'] = [] !== $legacyRuntimeReasons;
        $settings['legacyRuntimeReasons'] = $legacyRuntimeReasons;

        $response = new ExerciseRuntime();
        $response->exerciseId = $exerciseId;
        $response->title = $quiz->getTitle();
        $response->description = (string) $quiz->getDescription();
        $response->settings = $settings;
        $response->questions = $questions;
        $response->legacyUrls = $this->getLegacyUrls($operation, $quiz, $course, $session, $request);
        $response->questionCount = $this->countAnswerableQuestions($questions);
        $response->totalScore = $this->getTotalScore($questions);
        $requiresLegacyRuntime = true === ($settings['requiresLegacyRuntime'] ?? false);
        $hasRuntimeQuestions = [] !== $questions;
        $canSubmit = $runsAsLearner
            && $hasRuntimeQuestions
            && !$requiresLegacyRuntime
            && $attempt instanceof TrackEExercise
            && self::STATUS_INCOMPLETE === (string) $attempt->getStatus()
            && $this->canFinishWithVue($questions);

        $response->canManage = $canManage;
        $response->attempt = $attempt instanceof TrackEExercise ? $this->normalizeAttempt($operation, $attempt, $questions, $quiz) : null;
        $response->canStartAttempt = $runsAsLearner
            && $hasRuntimeQuestions
            && $this->canStartOrResumeAttempt($quiz, $course, $session);
        $response->canSubmit = $canSubmit;
        $response->usesLegacySubmit = $requiresLegacyRuntime;

        return $response;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     */
    private function canFinishWithVue(array $questions): bool
    {
        if ([] === $questions) {
            return false;
        }

        foreach ($questions as $question) {
            $type = (int) ($question['type'] ?? 0);
            if (!$this->isFinishSupportedQuestionType($type)) {
                return false;
            }
        }

        return true;
    }

    private function isFinishSupportedQuestionType(int $type): bool
    {
        return \in_array($type, self::UNIQUE_TYPES, true)
            || \in_array($type, self::MULTIPLE_TYPES, true)
            || \in_array($type, self::TRUE_FALSE_TYPES, true)
            || \in_array($type, self::FILL_BLANK_TYPES, true)
            || \in_array($type, self::MATCHING_TYPES, true)
            || \in_array($type, self::DRAGGABLE_TYPES, true)
            || \in_array($type, self::DROPDOWN_TYPES, true)
            || \in_array($type, self::CALCULATED_TYPES, true)
            || \in_array($type, self::FREE_ANSWER_TYPES, true)
            || \in_array($type, self::ORAL_EXPRESSION_TYPES, true)
            || \in_array($type, self::UPLOAD_ANSWER_TYPES, true)
            || \in_array($type, self::ONLYOFFICE_TYPES, true)
            || \in_array($type, self::ANNOTATION_TYPES, true)
            || \in_array($type, self::HOTSPOT_TYPES, true)
            || \in_array($type, self::STRUCTURAL_CONTENT_TYPES, true);
    }

    private function getRuntimeAttempt(Request $request, CQuiz $quiz, Course $course, ?Session $session, bool $canManage): ?TrackEExercise
    {
        $attemptId = $request->query->getInt('attemptId');
        if ($attemptId <= 0) {
            return null;
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('attempt')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('attempt.exeId = :attemptId')
            ->andWhere('IDENTITY(attempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setMaxResults(1)
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(attempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('attempt.session IS NULL');
        }

        if (!$canManage) {
            $user = $this->security->getUser();
            if (!$user instanceof User) {
                throw new AccessDeniedHttpException('A valid authenticated user is required.');
            }

            $queryBuilder
                ->andWhere('IDENTITY(attempt.user) = :userId')
                ->setParameter('userId', (int) $user->getId(), Types::INTEGER)
            ;
        }

        $attempt = $queryBuilder->getQuery()->getOneOrNullResult();

        return $attempt instanceof TrackEExercise ? $attempt : null;
    }

    /**
     * Whether the learner may still open the player, so the "Start test" button stays hidden once
     * the limit is spent. It mirrors the attempt processor: an incomplete attempt for the validated
     * learning-path context always reopens, otherwise a new one is allowed only while the counter
     * for that same context is below the maximum.
     */
    private function canStartOrResumeAttempt(CQuiz $quiz, Course $course, ?Session $session): bool
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $lpContext = $this->exerciseLearnpathVisibilityHelper->resolveValidatedAttemptTriple($quiz, $course, $session, $user);
        $exerciseId = (int) $quiz->getIid();
        $courseId = (int) $course->getId();
        $sessionId = null !== $session ? (int) $session->getId() : null;
        $userId = (int) $user->getId();

        if ($this->trackEExerciseRepository->countUserAttemptsInContext($exerciseId, $courseId, $sessionId, $userId, $lpContext, self::STATUS_INCOMPLETE) > 0) {
            return true;
        }

        $maxAttempt = (int) $quiz->getMaxAttempt();
        if ($maxAttempt <= 0) {
            return true;
        }

        return $this->trackEExerciseRepository->countUserAttemptsInContext($exerciseId, $courseId, $sessionId, $userId, $lpContext) < $maxAttempt;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     *
     * @return array<string, mixed>
     */
    private function normalizeAttempt(Operation $operation, TrackEExercise $attempt, array $questions, CQuiz $quiz): array
    {
        $questionIds = $this->parseQuestionIds((string) $attempt->getDataTracking());
        $expiredAt = null;
        $remainingSeconds = null;
        if (method_exists($attempt, 'getExpiredTimeControl')) {
            $expiredTimeControl = $attempt->getExpiredTimeControl();
            if ($expiredTimeControl instanceof DateTimeInterface) {
                $expiredAt = $expiredTimeControl->format(DateTimeInterface::ATOM);
                $remainingSeconds = max(0, $expiredTimeControl->getTimestamp() - time());
            }
        }

        $currentQuestionIndex = $this->getResumeQuestionIndex($attempt, $quiz, $questionIds);

        return [
            'attemptId' => (int) $attempt->getExeId(),
            'attemptNumber' => $this->getAttemptNumber($attempt),
            'status' => method_exists($attempt, 'getStatus') ? (string) $attempt->getStatus() : 'incomplete',
            'questionIds' => $questionIds,
            'currentQuestionIndex' => $currentQuestionIndex,
            'currentQuestionId' => (int) (
                $questionIds[$currentQuestionIndex]
                ?? ($questions[$currentQuestionIndex]['id'] ?? ($questionIds[0] ?? ($questions[0]['id'] ?? 0)))
            ),
            'totalQuestions' => \count($questions),
            'expiredAt' => $expiredAt,
            'remainingSeconds' => $remainingSeconds,
            'savedAnswers' => $this->getSavedAnswers($operation, (int) $attempt->getExeId(), $attempt->getCourse(), $attempt->getSession()),
            'reviewQuestionIds' => $this->parseQuestionIds((string) $attempt->getQuestionsToCheck()),
        ];
    }

    /**
     * @param array<int, int> $questionIds
     */
    private function getResumeQuestionIndex(TrackEExercise $attempt, ?CQuiz $quiz, array $questionIds): int
    {
        if (!$quiz instanceof CQuiz || 1 !== (int) $quiz->getPreventBackwards()) {
            return 0;
        }

        if ([] === $questionIds) {
            return 0;
        }

        $stepsCounter = max(0, (int) $attempt->getStepsCounter());
        if ($stepsCounter <= 0) {
            return 0;
        }

        return min($stepsCounter, \count($questionIds) - 1);
    }

    private function getAttemptNumber(TrackEExercise $attempt): int
    {
        $quiz = $attempt->getQuiz();
        $attemptId = (int) $attempt->getExeId();
        if (null === $quiz || null === $quiz->getIid() || $attemptId <= 0) {
            return 0;
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(previousAttempt.exeId)')
            ->from(TrackEExercise::class, 'previousAttempt')
            ->andWhere('IDENTITY(previousAttempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(previousAttempt.course) = :courseId')
            ->andWhere('IDENTITY(previousAttempt.user) = :userId')
            ->andWhere('previousAttempt.exeId <= :attemptId')
            ->andWhere('previousAttempt.origLpId = :lpId')
            ->andWhere('previousAttempt.origLpItemId = :lpItemId')
            ->andWhere('previousAttempt.origLpItemViewId = :lpItemViewId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $attempt->getCourse()->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $attempt->getUser()->getId(), Types::INTEGER)
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->setParameter('lpId', (int) $attempt->getOrigLpId(), Types::INTEGER)
            ->setParameter('lpItemId', (int) $attempt->getOrigLpItemId(), Types::INTEGER)
            ->setParameter('lpItemViewId', (int) $attempt->getOrigLpItemViewId(), Types::INTEGER)
        ;

        $session = $attempt->getSession();
        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(previousAttempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('previousAttempt.session IS NULL');
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * @return array<int|string, array<int, array<string, mixed>>>
     */
    private function getSavedAnswers(Operation $operation, int $attemptId, Course $course, ?Session $session): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('saved')
            ->addSelect('attemptFile', 'resourceNode', 'resourceFile')
            ->from(TrackEAttempt::class, 'saved')
            ->leftJoin('saved.attemptFiles', 'attemptFile')
            ->leftJoin('attemptFile.resourceNode', 'resourceNode')
            ->leftJoin('resourceNode.resourceFiles', 'resourceFile')
            ->andWhere('IDENTITY(saved.trackExercise) = :attemptId')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->orderBy('saved.questionId', 'ASC')
            ->addOrderBy('saved.position', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $savedAnswers = [];
        foreach ($rows as $row) {
            if (!$row instanceof TrackEAttempt) {
                continue;
            }

            $questionId = (int) $row->getQuestionId();
            if ($questionId <= 0) {
                continue;
            }

            $savedRow = [
                'answer' => $row->getAnswer(),
                'position' => null !== $row->getPosition() ? (int) $row->getPosition() : null,
                'secondsSpent' => method_exists($row, 'getSecondsSpent') ? (int) $row->getSecondsSpent() : 0,
            ];

            $files = $this->normalizeSavedAttemptFiles($operation, $row, $course, $session);
            if ([] !== $files) {
                $savedRow['files'] = $files;
            }

            $savedAnswers[$questionId][] = $savedRow;
        }

        return $savedAnswers;
    }

    /**
     * @return array<int, array{id: int, name: string, size: int, mimeType: string, url: string, inlineUrl: string, onlyofficeEditorUrl: string}>
     */
    private function normalizeSavedAttemptFiles(Operation $operation, TrackEAttempt $attemptRow, Course $course, ?Session $session): array
    {
        $files = [];
        foreach ($attemptRow->getAttemptFiles() as $attemptFile) {
            if (!$attemptFile instanceof AttemptFile) {
                continue;
            }

            $resourceNode = $attemptFile->getResourceNode();
            if (!$resourceNode instanceof ResourceNode || null === $resourceNode->getId()) {
                continue;
            }

            $resourceFile = $resourceNode->getResourceFiles()->first();
            $name = $resourceNode->getTitle();
            $size = 0;
            $mimeType = '';
            if ($resourceFile instanceof ResourceFile) {
                $name = $resourceFile->getOriginalName() ?: $resourceNode->getTitle();
                $size = (int) $resourceFile->getSize();
                $mimeType = (string) $resourceFile->getMimeType();
            }

            $files[] = [
                'id' => (int) $resourceNode->getId(),
                'name' => (string) ($name ?: 'answer-file'),
                'size' => $size,
                'mimeType' => $mimeType,
                'url' => $this->getAttemptFileDownloadUrl($attemptRow, $resourceNode, $course, $session),
                'inlineUrl' => $this->getAttemptFileDownloadUrl($attemptRow, $resourceNode, $course, $session, true),
                'onlyofficeEditorUrl' => $this->getOnlyofficeEditorUrl($operation, $attemptRow, $resourceNode, $course, $session),
            ];
        }

        return $files;
    }

    private function getAttemptFileDownloadUrl(
        TrackEAttempt $attemptRow,
        ResourceNode $resourceNode,
        Course $course,
        ?Session $session,
        bool $inline = false,
    ): string {
        $attempt = $attemptRow->getTrackEExercise();
        $quiz = $attempt->getQuiz();
        if (null === $quiz || null === $quiz->getIid() || null === $resourceNode->getId()) {
            return '';
        }

        $query = [
            'cid' => (int) $course->getId(),
        ];

        if (null !== $session) {
            $query['sid'] = (int) $session->getId();
        }

        if ($inline) {
            $query['inline'] = 1;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null !== $request) {
            foreach (['gid', 'origin', 'learnpath_id', 'learnpath_item_id', 'learnpath_item_view_id'] as $queryKey) {
                $value = $request->query->get($queryKey);
                if (null !== $value && '' !== (string) $value) {
                    $query[$queryKey] = (string) $value;
                }
            }
        }

        return \sprintf(
            '/api/exercise/runtime/%d/attempt/%d/file/%d/download?%s',
            (int) $quiz->getIid(),
            (int) $attempt->getExeId(),
            (int) $resourceNode->getId(),
            http_build_query($query)
        );
    }

    private function getOnlyofficeEditorUrl(Operation $operation, TrackEAttempt $attemptRow, ResourceNode $resourceNode, Course $course, ?Session $session): string
    {
        $attempt = $attemptRow->getTrackEExercise();
        $quiz = $attempt->getQuiz();
        $resourceNodeId = (int) ($resourceNode->getId() ?? 0);
        if (null === $quiz || null === $quiz->getIid() || $resourceNodeId <= 0) {
            return '';
        }

        $request = $this->requestStack->getCurrentRequest();
        $query = [
            'resourceNodeId' => $resourceNodeId,
            'exerciseId' => (int) $quiz->getIid(),
            'exeId' => (int) $attempt->getExeId(),
            'questionId' => (int) $attemptRow->getQuestionId(),
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'gid' => (int) $this->cidReqHelper->getGroupId(),
            'origin' => 'exercise',
            'embedded' => 1,
            'forceEdit' => 'true',
        ];

        return '/plugin/Onlyoffice/editor.php?'.http_build_query($query);
    }

    /**
     * @return array<int, int>
     */
    private function parseQuestionIds(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (string $id): int => (int) trim($id), explode(',', $value))));
    }

    private function canViewExercises(): bool
    {
        return $this->security->isGranted('ROLE_CURRENT_COURSE_STUDENT')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_STUDENT')
            || $this->userHelper->isTeacherOfCurrentCourse();
    }

    private function isLearnerRuntimeRequest(Request $request): bool
    {
        $origin = (string) $request->query->get('origin', '');
        $preview = strtolower(trim((string) $request->query->get('preview', '')));

        return 'learnpath' === $origin
            || $request->query->has('lp_init')
            || $request->query->has('learnpath_id')
            || $this->studentViewHelper->isActive()
            || \in_array($preview, ['1', 'true', 'yes'], true)
            || str_starts_with($preview, 'true');
    }

    private function getExerciseFromCurrentContext(int $exerciseId, Course $course, ?Session $session, bool $canManage): CQuiz
    {
        $quiz = $this->quizRepository->find($exerciseId);
        if (!$quiz instanceof CQuiz) {
            throw new NotFoundHttpException('The requested exercise was not found.');
        }

        $context = $this->quizRepository->findInCourseContextWithVisibility($exerciseId, $course, $session);
        if (null === $context) {
            throw new AccessDeniedHttpException('The requested exercise does not belong to the current course context.');
        }

        if (!$canManage) {
            $visibility = $context['visibility'];
            $now = new DateTimeImmutable();
            if (self::VISIBILITY_PUBLISHED !== $visibility
                && !$this->exerciseLearnpathVisibilityHelper->isVisibleThroughLearnpath($quiz, $course, $session)
            ) {
                throw new AccessDeniedHttpException('The requested exercise is not visible.');
            }

            if (null !== $quiz->getStartTime() && $quiz->getStartTime() > $now) {
                throw new AccessDeniedHttpException('The requested exercise is not available yet.');
            }

            if (null !== $quiz->getEndTime() && $quiz->getEndTime() < $now) {
                throw new AccessDeniedHttpException('The requested exercise is closed.');
            }
        }

        return $quiz;
    }

    /**
     * @return array<string, mixed>
     */
    private function getRuntimeSettings(CQuiz $quiz, Course $course, ?Session $session): array
    {
        $showGlossary = $this->shouldShowGlossaryInRuntime();

        return [
            'type' => (int) $quiz->getType(),
            'oneQuestionPerPage' => CQuiz::ONE_PER_PAGE === (int) $quiz->getType(),
            'randomQuestions' => (int) $quiz->getRandom(),
            'randomAnswers' => true === $quiz->getRandomAnswers(),
            'resultsDisabled' => (int) $quiz->getResultsDisabled(),
            'maxAttempt' => (int) $quiz->getMaxAttempt(),
            'feedbackType' => (int) $quiz->getFeedbackType(),
            'expiredTime' => (int) $quiz->getExpiredTime(),
            'duration' => $quiz->getDuration(),
            'propagateNegative' => (int) $quiz->getPropagateNeg(),
            'saveCorrectAnswers' => (int) ($quiz->getSaveCorrectAnswers() ?? 0),
            'reviewAnswers' => (int) $quiz->getReviewAnswers(),
            'randomByCategory' => (int) $quiz->getRandomByCategory(),
            'displayCategoryName' => (int) $quiz->getDisplayCategoryName(),
            'passPercentage' => $quiz->getPassPercentage(),
            'preventBackwards' => 1 === (int) $quiz->getPreventBackwards(),
            'hideQuestionNumber' => 1 === (int) $quiz->getHideQuestionNumber(),
            'hideQuestionTitle' => true === $quiz->isHideQuestionTitle(),
            'hideQuestionType' => true === $quiz->isHideQuestionType(),
            'showQuestionMaxScore' => $quiz->isShowQuestionMaxScore(),
            'showPreviousButton' => true === $quiz->isShowPreviousButton(),
            'hideAttemptsTable' => true === $quiz->isHideAttemptsTable(),
            'allowQuestionFeedbackReports' => $quiz->isQuestionFeedbackReportsAllowed(),
            'questionSelectionType' => (int) ($quiz->getQuestionSelectionType() ?? 0),
            'pageResultConfiguration' => $quiz->getPageResultConfiguration(),
            'autoLaunch' => true === $quiz->isAutoLaunch(),
            'notifications' => $quiz->getNotifications(),
            'accessCondition' => (string) $quiz->getAccessCondition(),
            'sound' => (string) ($quiz->getSound() ?? ''),
            'quizCategoryId' => null !== $quiz->getQuizCategory()?->getId() ? (int) $quiz->getQuizCategory()->getId() : null,
            'displayChartDegreeCertainty' => (int) $quiz->getDisplayChartDegreeCertainty(),
            'sendEmailChartDegreeCertainty' => (int) $quiz->getSendEmailChartDegreeCertainty(),
            'notDisplayBalancePercentageCategorieQuestion' => (int) $quiz->getNotDisplayBalancePercentageCategorieQuestion(),
            'displayChartDegreeCertaintyCategory' => (int) $quiz->getDisplayChartDegreeCertaintyCategory(),
            'gatherQuestionsCategories' => (int) $quiz->getGatherQuestionsCategories(),
            'startTime' => $this->formatDate($quiz->getStartTime()),
            'endTime' => $this->formatDate($quiz->getEndTime()),
            'textWhenFinished' => (string) $quiz->getTextWhenFinished(),
            'textWhenFinishedFailure' => (string) $quiz->getTextWhenFinishedFailure(),
            'preventCopyPaste' => $this->isSettingEnabled('exercise.quiz_prevent_copy_paste'),
            'keepAlivePingInterval' => $this->getKeepAlivePingInterval(),
            'confirmSavedAnswers' => $this->isSettingEnabled('exercise.quiz_confirm_saved_answers'),
            'checkAllAnswersBeforeEndTest' => $this->isSettingEnabled('exercise.quiz_check_all_answers_before_end_test'),
            'disableNewAttempts' => $this->isSettingEnabled('exercise.exercises_disable_new_attempts'),
            'allowTimePerQuestion' => $this->isSettingEnabled('exercise.allow_time_per_question'),
            'hasTimedQuestions' => $this->hasTimedQuestions($quiz),
            'blockCategoryQuestions' => $this->isBlockCategoryRuntimeEnabled($quiz),
            'imageZoomEnabled' => $this->isImageZoomEnabled(),
            'glossary' => [
                'enabled' => $showGlossary,
                'terms' => $showGlossary ? $this->getRuntimeGlossaryTerms($course, $session) : [],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function getLegacyRuntimeReasons(CQuiz $quiz): array
    {
        $reasons = [];

        foreach ($this->getOrderedQuestionRelations($quiz) as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (!$question instanceof CQuizQuestion) {
                continue;
            }

            $type = (int) $question->getType();
            if (\in_array($type, self::STRUCTURAL_CONTENT_TYPES, true)) {
                continue;
            }

            if (!$this->isFinishSupportedQuestionType($type)) {
                $reasons[] = self::LEGACY_RUNTIME_REASON_UNSUPPORTED_QUESTION;

                break;
            }
        }

        return array_values(array_unique($reasons));
    }

    private function hasTimedQuestions(CQuiz $quiz): bool
    {
        foreach ($this->getOrderedQuestionRelations($quiz) as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (!$question instanceof CQuizQuestion || \in_array((int) $question->getType(), self::STRUCTURAL_CONTENT_TYPES, true)) {
                continue;
            }

            if ((int) $question->getDuration() > 0) {
                return true;
            }
        }

        return false;
    }

    private function isBlockCategoryRuntimeEnabled(CQuiz $quiz): bool
    {
        if (!$this->isSettingEnabled('exercise.block_category_questions')) {
            return false;
        }

        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return false;
        }

        $row = $this->entityManager->createQueryBuilder()
            ->select('value')
            ->from(ExtraFieldValues::class, 'value')
            ->innerJoin('value.field', 'field')
            ->andWhere('value.itemId = :itemId')
            ->andWhere('field.itemType = :itemType')
            ->andWhere('field.variable = :variable')
            ->setParameter('itemId', $exerciseId, Types::INTEGER)
            ->setParameter('itemType', ExtraField::EXERCISE_FIELD_TYPE, Types::INTEGER)
            ->setParameter('variable', 'block_category', Types::STRING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (!$row instanceof ExtraFieldValues) {
            return false;
        }

        return \in_array(strtolower((string) ($row->getFieldValue() ?? '')), ['1', 'true', 'yes', 'on'], true);
    }

    private function isImageZoomEnabled(): bool
    {
        $value = $this->settingsManager->getSetting('exercise.quiz_image_zoom', true);
        if (\is_array($value)) {
            return isset($value['options'])
                || true === ($value['value'] ?? false)
                || 'true' === strtolower((string) ($value['value'] ?? ''))
                || '1' === (string) ($value['value'] ?? '');
        }

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function shouldShowGlossaryInRuntime(): bool
    {
        $value = strtolower(
            trim((string) $this->settingsManager->getSetting('glossary.show_glossary_in_extra_tools', true))
        );
        $isLearnpathContext = $this->isLearnpathRuntimeContext();

        return match ($value) {
            'exercise', 'document_and_exercise' => !$isLearnpathContext,
            'lp', 'document_and_lp' => $isLearnpathContext,
            'exercise_and_lp', 'document_and_exercise_and_lp', 'true', '1', 'yes' => true,
            default => false,
        };
    }

    private function isLearnpathRuntimeContext(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        return 'learnpath' === strtolower(trim((string) $request->query->get('origin', '')))
            || $request->query->has('lp_init')
            || $request->query->getInt('learnpath_id') > 0
            || $request->query->getInt('lp_id') > 0
            || $request->query->getInt('learnpath_item_id') > 0
            || $request->query->getInt('learnpath_item_view_id') > 0;
    }

    /**
     * @return array<int, array{id: int, title: string, description: string}>
     */
    private function getRuntimeGlossaryTerms(Course $course, ?Session $session): array
    {
        $items = $this->glossaryRepository
            ->getResourcesByCourse($course, $session, null, null, true, true)
            ->setMaxResults(200)
            ->getQuery()
            ->getResult()
        ;

        $terms = [];
        foreach ($items as $item) {
            if (!$item instanceof CGlossary || null === $item->getIid()) {
                continue;
            }

            $title = trim(strip_tags($item->getTitle()));
            if ('' === $title) {
                continue;
            }

            $terms[] = [
                'id' => (int) $item->getIid(),
                'title' => $title,
                'description' => trim(strip_tags((string) $item->getDescription())),
            ];
        }

        return $terms;
    }

    private function getKeepAlivePingInterval(): int
    {
        $interval = (int) $this->settingsManager->getSetting('exercise.quiz_keep_alive_ping_interval', true);
        if ($interval <= 0) {
            return 0;
        }

        return max(60, $interval);
    }

    private function isSettingEnabled(string $name): bool
    {
        return 'true' === $this->settingsManager->getSetting($name, true);
    }

    /**
     * @param array<int, int>|null $questionIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRuntimeQuestions(Operation $operation, CQuiz $quiz, Course $course, ?Session $session, bool $canManage, ?array $questionIds = null, ?TrackEExercise $attempt = null): array
    {
        $relations = $this->getOrderedQuestionRelations($quiz);
        $selectedQuestionIds = null !== $questionIds && [] !== $questionIds
            ? array_values(array_unique(array_map('intval', $questionIds)))
            : null;
        $selectedQuestionIdMap = null !== $selectedQuestionIds ? array_flip($selectedQuestionIds) : [];
        $mediaParents = [];
        $normalizedById = [];
        $includePageBreaks = !$this->usesRandomQuestionOrder($quiz);

        foreach ($relations as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (!$question instanceof CQuizQuestion || null === $question->getIid()) {
                continue;
            }

            $questionId = (int) $question->getIid();
            $questionType = (int) $question->getType();

            if (self::MEDIA_QUESTION === $questionType) {
                $mediaParents[$questionId] = $this->normalizeMediaParentQuestion($question);

                continue;
            }

            $isSelectedAttemptQuestion = null === $selectedQuestionIds || isset($selectedQuestionIdMap[$questionId]);
            $isPageBreak = self::PAGE_BREAK === $questionType;

            if (!$isSelectedAttemptQuestion && !($isPageBreak && $includePageBreaks)) {
                continue;
            }

            if ($isPageBreak && !$includePageBreaks) {
                continue;
            }

            $item = $this->normalizeQuestion(
                $operation,
                $question,
                $relation,
                $course,
                $session,
                $canManage,
                $attempt,
                true === $quiz->getRandomAnswers(),
                $this->buildAnswerShuffleSeed($quiz, $question, $attempt)
            );
            $normalizedById[$questionId] = $item;
        }

        foreach ($normalizedById as $questionId => &$item) {
            $parentId = (int) ($item['parentId'] ?? 0);
            if ($parentId <= 0) {
                continue;
            }

            if (!isset($mediaParents[$parentId])) {
                $item['parentId'] = 0;
                $item['parent'] = null;

                continue;
            }

            $item['parent'] = $mediaParents[$parentId];
        }
        unset($item);

        if (null !== $selectedQuestionIds && $this->usesRandomQuestionOrder($quiz)) {
            $orderedItems = [];
            foreach ($selectedQuestionIds as $position => $questionId) {
                if (!isset($normalizedById[$questionId])) {
                    continue;
                }

                $item = $normalizedById[$questionId];
                $item['position'] = $position + 1;
                $orderedItems[] = $item;
            }

            return $orderedItems;
        }

        $orderedItems = [];
        $position = 1;
        foreach ($normalizedById as $questionId => $item) {
            if (self::PAGE_BREAK !== (int) ($item['type'] ?? 0)) {
                $item['position'] = $position;
                $position++;
            }

            $orderedItems[] = $item;
        }

        return $orderedItems;
    }

    /**
     * @return array<int, CQuizRelQuestion>
     */
    private function getOrderedQuestionRelations(CQuiz $quiz): array
    {
        $relations = $this->entityManager->createQueryBuilder()
            ->select('relQuestion')
            ->addSelect('question')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->orderBy('relQuestion.questionOrder', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return array_values(array_filter($relations, static fn (mixed $relation): bool => $relation instanceof CQuizRelQuestion));
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeQuestion(Operation $operation, CQuizQuestion $question, CQuizRelQuestion $relation, Course $course, ?Session $session, bool $canManage, ?TrackEExercise $attempt = null, bool $shuffleAnswers = false, string $answerShuffleSeed = ''): array
    {
        $type = (int) $question->getType();

        $categorySummary = $this->getQuestionCategorySummary($question);

        return [
            'id' => (int) $question->getIid(),
            'title' => $question->getQuestion(),
            'description' => (string) $question->getDescription(),
            'type' => $type,
            'typeLabel' => SelectWordsQuestion::isMarked($question) ? SelectWordsQuestion::LABEL : $this->getQuestionTypeLabel($type),
            'score' => (float) $question->getPonderation(),
            'position' => (int) $relation->getQuestionOrder(),
            'parentId' => (int) ($question->getParentMediaId() ?? 0),
            'parent' => null,
            'mandatory' => 1 === (int) $question->getMandatory(),
            'duration' => $question->getDuration(),
            'difficulty' => max(1, (int) $question->getLevel()),
            'categoryIds' => $categorySummary['ids'],
            'primaryCategoryId' => $categorySummary['primaryId'],
            'primaryCategoryTitle' => $categorySummary['primaryTitle'],
            'canRevealTeacherData' => $canManage,
            'choices' => $this->getChoiceItems($question, $shuffleAnswers, $answerShuffleSeed),
            'trueFalseOptions' => $this->getQuestionOptions($question),
            'fillBlanks' => $this->getFillBlanksRuntime($question),
            'matching' => $this->getMatchingRuntime($question, $shuffleAnswers, $answerShuffleSeed),
            'selectWords' => SelectWordsQuestion::isMarked($question),
            'draggable' => $this->getDraggableRuntime($question, $shuffleAnswers, $answerShuffleSeed, $canManage),
            'dropdown' => $this->getDropdownRuntime($question, $shuffleAnswers, $answerShuffleSeed),
            'calculated' => $this->getCalculatedRuntime($question, $attempt),
            'annotation' => $this->getImageRuntime($operation, $question, $course, $session, [20]),
            'hotspot' => $this->getHotspotRuntime($operation, $question, $course, $session, $canManage),
            'onlyoffice' => $this->getOnlyofficeRuntime($operation, $question, $relation->getQuiz(), $course, $session, $attempt, $canManage),
            'reading' => $this->getReadingRuntime($question),
            'content' => $this->getContentRuntime($question),
            'isContent' => \in_array($type, self::STRUCTURAL_CONTENT_TYPES, true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeMediaParentQuestion(CQuizQuestion $question): array
    {
        return [
            'id' => (int) $question->getIid(),
            'title' => $question->getQuestion(),
            'description' => (string) $question->getDescription(),
            'type' => self::MEDIA_QUESTION,
            'typeLabel' => $this->getQuestionTypeLabel(self::MEDIA_QUESTION),
            'content' => [
                'title' => $question->getQuestion(),
                'description' => (string) $question->getDescription(),
            ],
        ];
    }

    private function usesRandomQuestionOrder(CQuiz $quiz): bool
    {
        $selectionType = (int) ($quiz->getQuestionSelectionType() ?? 0);

        return (int) $quiz->getRandom() > 0
            || (int) $quiz->getRandomByCategory() > 0
            || self::QUESTION_SELECTION_RANDOM === $selectionType
            || ($selectionType >= self::QUESTION_SELECTION_CATEGORIES_ORDERED_QUESTIONS_ORDERED
                && $selectionType <= self::QUESTION_SELECTION_CATEGORIES_RANDOM_QUESTIONS_RANDOM);
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     *
     * @return array{pages: array<int, array<string, mixed>>, usesStructuralPages: bool, forceGroupedByMedia: bool, effectiveOneQuestionPerPage: bool}
     */
    private function buildRuntimePages(CQuiz $quiz, array $questions): array
    {
        $questions = $this->trimPageBreakEdges($questions);
        $oneQuestionPerPage = CQuiz::ONE_PER_PAGE === (int) $quiz->getType();
        $hasMediaWithChildren = $this->hasMediaQuestionChildren($questions);
        $forceGroupedByMedia = $oneQuestionPerPage && $hasMediaWithChildren;
        $pages = [];

        if ($hasMediaWithChildren) {
            $groupIndexByParent = [];
            foreach ($questions as $question) {
                $type = (int) ($question['type'] ?? 0);
                if (self::PAGE_BREAK === $type || self::MEDIA_QUESTION === $type) {
                    continue;
                }

                $parentId = (int) ($question['parentId'] ?? 0);
                if ($parentId > 0) {
                    if (!isset($groupIndexByParent[$parentId])) {
                        $groupIndexByParent[$parentId] = \count($pages);
                        $pages[] = [
                            'type' => 'media_group',
                            'media' => $question['parent'] ?? null,
                            'questionIds' => [],
                        ];
                    }

                    $pages[$groupIndexByParent[$parentId]]['questionIds'][] = (int) $question['id'];

                    continue;
                }

                $pages[] = [
                    'type' => 'questions',
                    'media' => null,
                    'questionIds' => [(int) $question['id']],
                ];
            }

            return [
                'pages' => $this->reindexPages($pages),
                'usesStructuralPages' => true,
                'forceGroupedByMedia' => $forceGroupedByMedia,
                'effectiveOneQuestionPerPage' => true,
            ];
        }

        if (!$oneQuestionPerPage) {
            $currentPage = [
                'type' => 'questions',
                'media' => null,
                'pageBreak' => null,
                'questionIds' => [],
            ];

            foreach ($questions as $question) {
                $type = (int) ($question['type'] ?? 0);
                if (self::MEDIA_QUESTION === $type) {
                    continue;
                }

                if (self::PAGE_BREAK === $type) {
                    if ([] !== $currentPage['questionIds'] || null !== $currentPage['pageBreak']) {
                        $pages[] = $currentPage;
                    }

                    $currentPage = [
                        'type' => 'questions',
                        'media' => null,
                        'pageBreak' => $this->normalizePageBreakForPage($question),
                        'questionIds' => [],
                    ];

                    continue;
                }

                $currentPage['questionIds'][] = (int) $question['id'];
            }

            if ([] !== $currentPage['questionIds'] || null !== $currentPage['pageBreak']) {
                $pages[] = $currentPage;
            }

            if ([] === $pages) {
                $pages[] = [
                    'type' => 'questions',
                    'media' => null,
                    'pageBreak' => null,
                    'questionIds' => [],
                ];
            }

            $usesStructuralPages = \count($pages) > 1 || $this->containsPageBreak($questions);

            return [
                'pages' => $this->reindexPages($pages),
                'usesStructuralPages' => $usesStructuralPages,
                'forceGroupedByMedia' => false,
                'effectiveOneQuestionPerPage' => $usesStructuralPages,
            ];
        }

        foreach ($questions as $question) {
            $type = (int) ($question['type'] ?? 0);
            if (\in_array($type, [self::MEDIA_QUESTION, self::PAGE_BREAK], true)) {
                continue;
            }

            $pages[] = [
                'type' => 'questions',
                'media' => null,
                'pageBreak' => null,
                'questionIds' => [(int) $question['id']],
            ];
        }

        return [
            'pages' => $this->reindexPages($pages),
            'usesStructuralPages' => false,
            'forceGroupedByMedia' => false,
            'effectiveOneQuestionPerPage' => true,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     *
     * @return array<int, array<string, mixed>>
     */
    private function trimPageBreakEdges(array $questions): array
    {
        while ([] !== $questions && self::PAGE_BREAK === (int) ($questions[array_key_first($questions)]['type'] ?? 0)) {
            array_shift($questions);
        }

        while ([] !== $questions && self::PAGE_BREAK === (int) ($questions[array_key_last($questions)]['type'] ?? 0)) {
            array_pop($questions);
        }

        return array_values($questions);
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     */
    private function hasMediaQuestionChildren(array $questions): bool
    {
        foreach ($questions as $question) {
            if ((int) ($question['parentId'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     */
    private function containsPageBreak(array $questions): bool
    {
        foreach ($questions as $question) {
            if (self::PAGE_BREAK === (int) ($question['type'] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $question
     *
     * @return array<string, mixed>
     */
    private function normalizePageBreakForPage(array $question): array
    {
        return [
            'id' => (int) ($question['id'] ?? 0),
            'title' => (string) ($question['title'] ?? ''),
            'description' => (string) ($question['description'] ?? ''),
            'content' => $question['content'] ?? null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $pages
     *
     * @return array<int, array<string, mixed>>
     */
    private function reindexPages(array $pages): array
    {
        $result = [];
        foreach ($this->removeEmptyRuntimePages($pages) as $index => $page) {
            $page['index'] = $index;
            $page['number'] = $index + 1;
            $result[] = $page;
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $pages
     *
     * @return array<int, array<string, mixed>>
     */
    private function removeEmptyRuntimePages(array $pages): array
    {
        $result = [];
        foreach ($pages as $page) {
            if (!\is_array($page)) {
                continue;
            }

            $questionIds = array_values(array_filter(
                array_map(static fn (mixed $questionId): int => (int) $questionId, (array) ($page['questionIds'] ?? [])),
                static fn (int $questionId): bool => $questionId > 0
            ));
            $page['questionIds'] = $questionIds;

            if ([] !== $questionIds || $this->hasVisibleRuntimePageContent($page)) {
                $result[] = $page;
            }
        }

        return array_values($result);
    }

    /**
     * @param array<string, mixed> $page
     */
    private function hasVisibleRuntimePageContent(array $page): bool
    {
        $media = \is_array($page['media'] ?? null) ? $page['media'] : [];
        $mediaContent = \is_array($media['content'] ?? null) ? $media['content'] : [];
        $pageBreak = \is_array($page['pageBreak'] ?? null) ? $page['pageBreak'] : [];
        $pageBreakContent = \is_array($pageBreak['content'] ?? null) ? $pageBreak['content'] : [];

        return $this->hasNonEmptyText($media['title'] ?? null)
            || $this->hasNonEmptyText($media['description'] ?? null)
            || $this->hasNonEmptyText($mediaContent['description'] ?? null)
            || $this->hasNonEmptyText($pageBreak['title'] ?? null)
            || $this->hasNonEmptyText($pageBreak['description'] ?? null)
            || $this->hasNonEmptyText($pageBreakContent['description'] ?? null);
    }

    private function hasNonEmptyText(mixed $value): bool
    {
        return \is_string($value) && '' !== trim($value);
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     */
    private function countAnswerableQuestions(array $questions): int
    {
        $total = 0;
        foreach ($questions as $question) {
            if (\in_array((int) ($question['type'] ?? 0), self::STRUCTURAL_CONTENT_TYPES, true)) {
                continue;
            }

            $total++;
        }

        return $total;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getChoiceItems(CQuizQuestion $question, bool $shuffleAnswers = false, string $shuffleSeed = ''): array
    {
        $type = (int) $question->getType();
        if (!\in_array($type, [1, 2, 9, 10, 11, 12, 14, 17, 21, 22], true)) {
            return [];
        }

        $items = [];
        foreach ($this->getOrderedAnswers($question) as $answer) {
            $items[] = [
                'id' => (int) $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'position' => (int) $answer->getPosition(),
            ];
        }

        return $this->stableShuffleItems($items, $shuffleAnswers, $shuffleSeed);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getQuestionOptions(CQuizQuestion $question): array
    {
        $options = [];
        foreach ($question->getOptions() as $option) {
            if (!$option instanceof CQuizQuestionOption || null === $option->getIid()) {
                continue;
            }

            $options[] = [
                'id' => (int) $option->getIid(),
                'title' => (string) $option->getTitle(),
                'position' => (int) $option->getPosition(),
            ];
        }

        usort($options, static fn (array $a, array $b): int => ((int) $a['position']) <=> ((int) $b['position']));

        return $options;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getFillBlanksRuntime(CQuizQuestion $question): ?array
    {
        if (!\in_array((int) $question->getType(), [3, 27], true)) {
            return null;
        }

        $answer = $this->getFirstAnswer($question);
        if (!$answer instanceof CQuizAnswer) {
            return null;
        }

        $parsed = $this->parseFillBlanksAnswer($answer->getAnswer());

        return [
            'segments' => $this->buildFillBlankSegments($parsed['text'], $parsed['sizes'], $parsed['separator']),
            'separator' => $parsed['separator'],
            'switchable' => $parsed['switchable'],
            'caseInsensitive' => 'case:false' === (string) $question->getExtra(),
        ];
    }

    /**
     * @return array{text: string, weights: array<int, float>, sizes: array<int, int>, separator: int, switchable: bool}
     */
    private function parseFillBlanksAnswer(string $encodedAnswer): array
    {
        $parts = explode('::', $encodedAnswer, 2);
        $text = (string) ($parts[0] ?? '');
        $systemString = (string) ($parts[1] ?? '');
        $switchableParts = explode('@', $systemString, 2);
        $details = explode(':', (string) ($switchableParts[0] ?? ''));
        $weights = $this->parseFloatList((string) ($details[0] ?? ''));
        $sizes = [];
        $separator = 0;

        if (\count($details) >= 3) {
            $sizes = $this->parseIntegerList((string) ($details[1] ?? ''));
            $separator = max(0, (int) ($details[2] ?? 0));
        }

        if ([] === $sizes) {
            foreach ($this->extractFillBlankAnswers($text, $separator) as $_blank) {
                $sizes[] = 200;
            }
        }

        return [
            'text' => $text,
            'weights' => $weights,
            'sizes' => $sizes,
            'separator' => $separator,
            'switchable' => '1' === (string) ($switchableParts[1] ?? ''),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildFillBlankSegments(string $text, array $sizes, int $separator): array
    {
        [$start, $end] = $this->getFillBlankSeparators($separator);
        $pattern = '/'.preg_quote($start, '/').'(.*?)'.preg_quote($end, '/').'/s';
        $segments = [];
        $offset = 0;
        $blankIndex = 0;

        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $index => $match) {
                $fullMatch = (string) $match[0];
                $position = (int) $match[1];
                $plainText = substr($text, $offset, $position - $offset);

                if ('' !== $plainText) {
                    $segments[] = ['type' => 'text', 'text' => $plainText];
                }

                $segment = [
                    'type' => 'blank',
                    'position' => $blankIndex + 1,
                    'inputSize' => (int) ($sizes[$blankIndex] ?? 200),
                ];

                $blankContent = (string) ($matches[1][$index][0] ?? '');
                $menuOptions = $this->getFillBlankMenuOptions($blankContent);
                if ([] !== $menuOptions) {
                    shuffle($menuOptions);
                    $segment['options'] = $menuOptions;
                }

                $segments[] = $segment;

                $offset = $position + \strlen($fullMatch);
                ++$blankIndex;
            }
        }

        $remainingText = substr($text, $offset);
        if (false !== $remainingText && '' !== $remainingText) {
            $segments[] = ['type' => 'text', 'text' => $remainingText];
        }

        return $segments;
    }

    /**
     * A blank written with a single "|" (e.g. [Lima|Paris|Bogota]) is a menu:
     * the first item is the correct answer, the rest are distractors. A
     * double "||" (e.g. [Lima||Cusco]) means "several accepted free-text
     * answers" instead and must not be treated as a menu. Mirrors the
     * detection in ExerciseAttemptScoringService::isFillBlankStudentAnswerGood().
     *
     * @return array<int, string>
     */
    private function getFillBlankMenuOptions(string $blankContent): array
    {
        if (!str_contains($blankContent, '|') || str_contains($blankContent, '||')) {
            return [];
        }

        return array_map(
            static fn (string $option): string => trim(html_entity_decode($option, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            explode('|', $blankContent),
        );
    }

    /**
     * @return array<int, string>
     */
    private function extractFillBlankAnswers(string $text, int $separator): array
    {
        [$start, $end] = $this->getFillBlankSeparators($separator);
        $pattern = '/'.preg_quote($start, '/').'(.*?)'.preg_quote($end, '/').'/s';
        preg_match_all($pattern, $text, $matches);

        return array_map(static fn (string $value): string => trim($value), $matches[1] ?? []);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function getFillBlankSeparators(int $separator): array
    {
        return match ($separator) {
            1 => ['{', '}'],
            2 => ['(', ')'],
            3 => ['*', '*'],
            4 => ['#', '#'],
            5 => ['%', '%'],
            6 => ['$', '$'],
            default => ['[', ']'],
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getMatchingRuntime(CQuizQuestion $question, bool $shuffleAnswers = false, string $shuffleSeed = ''): ?array
    {
        if (!\in_array((int) $question->getType(), [4, 19, 24, 25], true)) {
            return null;
        }

        $options = [];
        $prompts = [];
        foreach ($this->getOrderedAnswers($question) as $answer) {
            $correct = (int) ($answer->getCorrect() ?? 0);
            if ($correct <= 0) {
                $options[] = [
                    'id' => (int) $answer->getIid(),
                    'label' => $this->getMatchingOptionLabel(\count($options) + 1),
                    'answer' => $answer->getAnswer(),
                    'neutral' => SelectWordsQuestion::isMarked($question) && 1 === (int) $answer->getPosition(),
                    'position' => (int) $answer->getPosition(),
                ];

                continue;
            }

            $prompts[] = [
                'id' => (int) $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'position' => (int) $answer->getPosition(),
            ];
        }

        return [
            'options' => $this->stableShuffleItems($options, $shuffleAnswers, $shuffleSeed.':matching-options'),
            'prompts' => $prompts,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getDraggableRuntime(CQuizQuestion $question, bool $shuffleAnswers, string $shuffleSeed, bool $canManage): ?array
    {
        if (18 !== (int) $question->getType()) {
            return null;
        }

        $items = [];
        $answers = $this->getOrderedAnswers($question);
        $targetPositions = ExerciseDraggableAnswerHelper::getTargetPositions($answers);
        foreach ($answers as $answer) {
            $targetPosition = $targetPositions[(int) $answer->getIid()] ?? 0;
            if ($targetPosition <= 0) {
                continue;
            }

            $item = [
                'id' => (int) $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'position' => (int) $answer->getPosition(),
            ];

            if ($canManage) {
                $item['targetPosition'] = $targetPosition;
                $item['score'] = (float) $answer->getPonderation();
            }

            $items[] = $item;
        }

        return [
            'orientation' => \in_array((string) $question->getExtra(), ['h', 'v'], true) ? (string) $question->getExtra() : 'h',
            'items' => $this->stableShuffleItems($items, $shuffleAnswers, $shuffleSeed.':draggable-items'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getDropdownRuntime(CQuizQuestion $question, bool $shuffleAnswers = false, string $shuffleSeed = ''): ?array
    {
        if (!\in_array((int) $question->getType(), [28, 29], true)) {
            return null;
        }

        $options = [];
        foreach ($this->getOrderedAnswers($question) as $answer) {
            $options[] = [
                'id' => (int) $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'position' => (int) $answer->getPosition(),
            ];
        }

        return ['options' => $this->stableShuffleItems($options, $shuffleAnswers, $shuffleSeed.':dropdown-options')];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getCalculatedRuntime(CQuizQuestion $question, ?TrackEExercise $attempt = null): ?array
    {
        if (!\in_array((int) $question->getType(), self::CALCULATED_TYPES, true)) {
            return null;
        }

        $answer = $this->getFirstAnswer($question);
        if (!$answer instanceof CQuizAnswer) {
            return ['text' => '', 'formulas' => []];
        }

        $parsed = $this->parseCalculatedAnswer((string) $answer->getAnswer());
        $exeId = $attempt instanceof TrackEExercise ? $attempt->getExeId() : 0;
        $questionIid = (int) ($question->getIid() ?? 0);

        $text = $parsed['text'];
        foreach ($parsed['variables'] as $name => $variable) {
            $value = $this->generateCalculatedVariableValue(
                (string) $variable['intervals'],
                (int) $variable['decimals'],
                $exeId,
                $questionIid,
                $name
            );
            $text = str_replace('[#'.$name.']', $this->formatCalculatedValue($value, (int) $variable['decimals']), $text);
        }

        $formulas = [];
        foreach ($parsed['formulas'] as $formula) {
            $formulas[] = [
                'name' => $formula['name'],
                'tolerance' => $formula['tolerance'],
                'toleranceType' => $formula['toleranceType'],
                'decimals' => $formula['decimals'],
                'score' => $formula['score'],
            ];
        }

        return [
            'text' => $text,
            'formulas' => $formulas,
        ];
    }

    /**
     * Deterministically derives a calculated-answer variable's value from its interval spec, seeded by
     * (exam attempt, question, variable name) so the same attempt always sees the same generated values
     * without needing to persist them — the same idea as the crc32-based stable selection this replaces,
     * extended from "pick a stored variation" to "generate a value".
     *
     * Mirrors the interval mini-language read by the legacy CalculatedAnswer::generateFromIntervals():
     * "42" (fixed), "1-10" (range), "220|330|440" (list), "1-10|2" (range with step),
     * "1-10*20-30" (multiple ranges, one is picked).
     */
    private function generateCalculatedVariableValue(string $intervals, int $decimals, int $exeId, int $questionIid, string $variableName): float
    {
        if (is_numeric($intervals)) {
            return round((float) $intervals, $decimals);
        }

        $intervalList = explode('*', $intervals);
        $chosenInterval = $intervalList[$this->calculatedSeedIndex($exeId, $questionIid, $variableName, 0, \count($intervalList))];

        if (is_numeric($chosenInterval)) {
            return round((float) $chosenInterval, $decimals);
        }

        if (str_contains($chosenInterval, '|')) {
            $parts = explode('|', $chosenInterval);
            $allNumeric = true;
            foreach ($parts as $part) {
                if (!is_numeric(trim($part))) {
                    $allNumeric = false;

                    break;
                }
            }

            if ($allNumeric) {
                $index = $this->calculatedSeedIndex($exeId, $questionIid, $variableName, 1, \count($parts));

                return round((float) $parts[$index], $decimals);
            }

            [$chosenInterval, $step] = explode('|', $chosenInterval, 2);
            $step = (float) $step;
            [$minimum, $maximum] = $this->parseCalculatedInterval($chosenInterval);
            if ($minimum > $maximum) {
                [$minimum, $maximum] = [$maximum, $minimum];
            }

            if ($step <= 0) {
                return $minimum;
            }

            $factor = 10 ** $decimals;
            $minimumScaled = (int) round($minimum * $factor);
            $maximumScaled = (int) round($maximum * $factor);
            $stepScaled = max(1, (int) round($step * $factor));
            $steps = (int) floor(($maximumScaled - $minimumScaled) / $stepScaled);
            $chosenStep = $this->calculatedSeedIndex($exeId, $questionIid, $variableName, 2, $steps + 1);

            return round(($minimumScaled + $chosenStep * $stepScaled) / $factor, $decimals);
        }

        [$minimum, $maximum] = $this->parseCalculatedInterval($chosenInterval);
        if ($minimum > $maximum) {
            [$minimum, $maximum] = [$maximum, $minimum];
        }

        if (0 === $decimals) {
            $offset = $this->calculatedSeedIndex($exeId, $questionIid, $variableName, 3, ((int) $maximum - (int) $minimum) + 1);

            return (float) ((int) $minimum + $offset);
        }

        $fraction = $this->calculatedSeedFraction($exeId, $questionIid, $variableName, 4);

        return round($minimum + ($fraction * ($maximum - $minimum)), $decimals);
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function parseCalculatedInterval(string $interval): array
    {
        $parts = preg_split('/(?<!^)-(?!$)/', trim($interval), 2);
        if (2 !== \count($parts)) {
            return [0.0, 0.0];
        }

        return [(float) trim($parts[0]), (float) trim($parts[1])];
    }

    private function calculatedSeedFraction(int $exeId, int $questionIid, string $variableName, int $salt): float
    {
        // md5, not crc32: crc32 barely mixes a short trailing difference (the variable name) into its
        // high-order bits, so short names sharing a common exeId:questionIid prefix (e.g. #a, #b, #c, #d)
        // produced near-identical fractions and collided into the same drawn value almost every time.
        return hexdec(substr(md5(\sprintf('%d:%d:%s:%d', $exeId, $questionIid, $variableName, $salt)), 0, 8)) / 4294967295;
    }

    private function calculatedSeedIndex(int $exeId, int $questionIid, string $variableName, int $salt, int $count): int
    {
        if ($count <= 1) {
            return 0;
        }

        return (int) floor($this->calculatedSeedFraction($exeId, $questionIid, $variableName, $salt) * $count) % $count;
    }

    private function formatCalculatedValue(float $value, int $decimals): string
    {
        if (0 === $decimals) {
            return (string) (int) round($value);
        }

        return rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    }

    /**
     * @return array{ids: array<int, int>, primaryId: int, primaryTitle: string}
     */
    private function getQuestionCategorySummary(CQuizQuestion $question): array
    {
        $ids = [];
        $primaryId = 0;
        $primaryTitle = 'General';

        foreach ($question->getCategories() as $category) {
            if (!$category instanceof CQuizQuestionCategory || null === $category->getIid()) {
                continue;
            }

            $categoryId = (int) $category->getIid();
            $ids[] = $categoryId;
            if (0 === $primaryId) {
                $primaryId = $categoryId;
                $primaryTitle = $category->getTitle();
            }
        }

        return [
            'ids' => array_values(array_unique($ids)),
            'primaryId' => $primaryId,
            'primaryTitle' => $primaryTitle,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getHotspotRuntime(Operation $operation, CQuizQuestion $question, Course $course, ?Session $session, bool $canManage): ?array
    {
        $questionType = (int) $question->getType();
        if (!\in_array($questionType, self::HOTSPOT_TYPES, true)) {
            return null;
        }

        $image = $this->getImageRuntime($operation, $question, $course, $session, self::HOTSPOT_TYPES) ?? [
            'imageName' => '',
            'imageUrl' => '',
        ];
        $zones = [];
        $maxClicks = 0;

        foreach ($this->getOrderedAnswers($question) as $answer) {
            $hotspotType = (string) ($answer->getHotspotType() ?: 'square');
            $allowedTypes = 8 === $questionType ? ['delineation', 'oar'] : ['square', 'circle', 'poly'];
            if (!\in_array($hotspotType, $allowedTypes, true)) {
                continue;
            }

            if ((float) $answer->getPonderation() > 0.0) {
                ++$maxClicks;
            }

            $zone = [
                'id' => (int) $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'position' => (int) $answer->getPosition(),
                'hotspotType' => $hotspotType,
            ];

            if ($canManage) {
                $zone['score'] = (float) $answer->getPonderation();
                $zone['coordinates'] = (string) ($answer->getHotspotCoordinates() ?: '');
            }

            $zones[] = $zone;
        }

        return [
            'imageName' => (string) ($image['imageName'] ?? ''),
            'imageUrl' => (string) ($image['imageUrl'] ?? ''),
            'maxClicks' => max(1, $maxClicks),
            'combination' => 26 === $questionType,
            'delineation' => 8 === $questionType,
            'zones' => $zones,
        ];
    }

    /**
     * @param array<int, int> $allowedTypes
     *
     * @return array<string, mixed>|null
     */
    private function getImageRuntime(Operation $operation, CQuizQuestion $question, Course $course, ?Session $session, array $allowedTypes): ?array
    {
        if (!\in_array((int) $question->getType(), $allowedTypes, true)) {
            return null;
        }

        $imageName = '';
        $imageUrl = '';
        $resourceNode = $question->getResourceNode();
        if (null !== $resourceNode) {
            $resourceFile = $resourceNode->getResourceFiles()->first();
            if ($resourceFile instanceof ResourceFile) {
                $imageName = (string) $resourceFile->getOriginalName();
                $imageUrl = $this->appendCourseContextToUrl($operation, $this->questionRepository->getHotSpotImageUrl($question), $course, $session);
            }
        }

        return [
            'imageName' => $imageName,
            'imageUrl' => $imageUrl,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getOnlyofficeRuntime(
        Operation $operation,
        CQuizQuestion $question,
        CQuiz $quiz,
        Course $course,
        ?Session $session,
        ?TrackEExercise $attempt,
        bool $canManage,
    ): ?array {
        if (self::ANSWER_IN_OFFICE_DOC !== (int) $question->getType()) {
            return null;
        }

        $templateName = (string) ($question->getExtra() ?: '');
        $templateUrl = '';
        $resourceNode = $question->getResourceNode();
        if (null !== $resourceNode) {
            $resourceFile = $resourceNode->getResourceFiles()->first();
            if ($resourceFile instanceof ResourceFile) {
                $templateName = (string) ($resourceFile->getOriginalName() ?: $templateName ?: $resourceNode->getTitle());
                $templateUrl = $this->appendCourseContextToUrl(
                    $operation,
                    $this->questionRepository->getResourceFileUrl($question),
                    $course,
                    $session
                );
            }
        }

        $editorUrl = '';
        if ($attempt instanceof TrackEExercise) {
            $attemptRow = $this->getOnlyofficeAttemptRow((int) $attempt->getExeId(), (int) $question->getIid());
            if ($attemptRow instanceof TrackEAttempt) {
                foreach ($attemptRow->getAttemptFiles() as $attemptFile) {
                    $attemptResourceNode = $attemptFile->getResourceNode();
                    if ($attemptResourceNode instanceof ResourceNode) {
                        $editorUrl = $this->getOnlyofficeEditorUrl($operation, $attemptRow, $attemptResourceNode, $course, $session);

                        break;
                    }
                }
            }
        } elseif ($canManage && $resourceNode instanceof ResourceNode) {
            $editorUrl = $this->getOnlyofficePreviewEditorUrl($operation, $quiz, $question, $resourceNode, $course, $session);
        }

        return [
            'templateName' => $templateName,
            'templateUrl' => $templateUrl,
            'editorUrl' => $editorUrl,
            'manualCorrection' => true,
        ];
    }

    private function getOnlyofficePreviewEditorUrl(
        Operation $operation,
        CQuiz $quiz,
        CQuizQuestion $question,
        ResourceNode $resourceNode,
        Course $course,
        ?Session $session,
    ): string {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        $questionId = (int) ($question->getIid() ?? 0);
        $resourceNodeId = (int) ($resourceNode->getId() ?? 0);

        if ($exerciseId <= 0 || $questionId <= 0 || $resourceNodeId <= 0) {
            return '';
        }

        $request = $this->requestStack->getCurrentRequest();
        $query = [
            'resourceNodeId' => $resourceNodeId,
            'exerciseId' => $exerciseId,
            'questionId' => $questionId,
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'gid' => (int) $this->cidReqHelper->getGroupId(),
            'origin' => 'exercise',
            'embedded' => 1,
            'readOnly' => 1,
            'exercisePreview' => 1,
        ];

        return '/plugin/Onlyoffice/editor.php?'.http_build_query($query);
    }

    private function getOnlyofficeAttemptRow(int $attemptId, int $questionId): ?TrackEAttempt
    {
        $row = $this->entityManager->createQueryBuilder()
            ->select('saved')
            ->addSelect('attemptFile', 'resourceNode', 'resourceFile')
            ->from(TrackEAttempt::class, 'saved')
            ->leftJoin('saved.attemptFiles', 'attemptFile')
            ->leftJoin('attemptFile.resourceNode', 'resourceNode')
            ->leftJoin('resourceNode.resourceFiles', 'resourceFile')
            ->andWhere('IDENTITY(saved.trackExercise) = :attemptId')
            ->andWhere('saved.questionId = :questionId')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->setParameter('questionId', $questionId, Types::INTEGER)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $row instanceof TrackEAttempt ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getReadingRuntime(CQuizQuestion $question): ?array
    {
        if (21 !== (int) $question->getType()) {
            return null;
        }

        return [
            'speed' => match (max(1, (int) $question->getLevel())) {
                1 => 50,
                2 => 100,
                3 => 175,
                4 => 300,
                default => 600,
            },
            'text' => (string) $question->getDescription(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getContentRuntime(CQuizQuestion $question): ?array
    {
        if (!\in_array((int) $question->getType(), self::STRUCTURAL_CONTENT_TYPES, true)) {
            return null;
        }

        return [
            'title' => $question->getQuestion(),
            'description' => (string) $question->getDescription(),
        ];
    }

    private function buildAnswerShuffleSeed(CQuiz $quiz, CQuizQuestion $question, ?TrackEExercise $attempt): string
    {
        $attemptPart = $attempt instanceof TrackEExercise ? (string) $attempt->getExeId() : 'preview';

        return implode(':', [
            'exercise',
            (string) $quiz->getIid(),
            'attempt',
            $attemptPart,
            'question',
            (string) $question->getIid(),
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function stableShuffleItems(array $items, bool $shuffle, string $seed): array
    {
        if (!$shuffle || \count($items) < 2) {
            return $items;
        }

        usort(
            $items,
            static function (array $first, array $second) use ($seed): int {
                $firstId = (string) ($first['id'] ?? $first['position'] ?? '');
                $secondId = (string) ($second['id'] ?? $second['position'] ?? '');

                return crc32($seed.':'.$firstId) <=> crc32($seed.':'.$secondId);
            }
        );

        return array_values($items);
    }

    /**
     * @return array<int, CQuizAnswer>
     */
    private function getOrderedAnswers(CQuizQuestion $question): array
    {
        $answers = $this->entityManager->createQueryBuilder()
            ->select('answer')
            ->from(CQuizAnswer::class, 'answer')
            ->andWhere('IDENTITY(answer.question) = :questionId')
            ->setParameter('questionId', (int) $question->getIid(), Types::INTEGER)
            ->orderBy('answer.position', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return array_values(array_filter($answers, static fn (mixed $answer): bool => $answer instanceof CQuizAnswer));
    }

    private function getFirstAnswer(CQuizQuestion $question): ?CQuizAnswer
    {
        $answers = $this->getOrderedAnswers($question);

        return $answers[0] ?? null;
    }

    private function appendCourseContextToUrl(Operation $operation, string $url, Course $course, ?Session $session): string
    {
        if ('' === $url) {
            return '';
        }

        $request = $this->requestStack->getCurrentRequest();
        $params = [
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? $this->cidReqHelper->getSessionId() ?? 0),
            'gid' => (int) $this->cidReqHelper->getGroupId(),
        ];

        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($params);
    }

    /**
     * Parses the stored "wording@@@#name:intervals::decimals;=name:formula:tolerance:type:decimals:score;..."
     * encoding shared with the legacy exercise tool (public/main/exercise/calculated_answer.class.php).
     *
     * @return array{
     *     text: string,
     *     variables: array<string, array{name: string, intervals: string, decimals: int}>,
     *     formulas: array<string, array{name: string, formula: string, tolerance: float, toleranceType: string, decimals: int, score: float}>
     * }
     */
    private function parseCalculatedAnswer(string $answer): array
    {
        $parts = explode('@@@', $answer, 2);
        $text = (string) ($parts[0] ?? '');
        $encodedData = (string) ($parts[1] ?? '');

        $variables = [];
        $formulas = [];

        foreach (explode(';', trim($encodedData, ';')) as $item) {
            if ('' === $item) {
                continue;
            }

            $bits = explode(':', $item);
            if (str_starts_with($item, '#') && \count($bits) >= 4) {
                $name = ltrim($bits[0], '#');
                // Backward compatibility with the old "name:min:max:decimals" encoding (bits[2] holds max);
                // the current format leaves bits[2] empty and encodes the whole range in bits[1].
                $intervals = '' !== $bits[2] ? $bits[1].'-'.$bits[2] : $bits[1];
                $variables[$name] = [
                    'name' => $name,
                    'intervals' => $intervals,
                    'decimals' => (int) $bits[3],
                ];
            } elseif (str_starts_with($item, '=') && \count($bits) >= 6) {
                $name = ltrim($bits[0], '=');
                $formulas[$name] = [
                    'name' => $name,
                    'formula' => $bits[1],
                    'tolerance' => (float) $bits[2],
                    'toleranceType' => $bits[3],
                    'decimals' => (int) $bits[4],
                    'score' => (float) $bits[5],
                ];
            }
        }

        return ['text' => $text, 'variables' => $variables, 'formulas' => $formulas];
    }

    /**
     * @return array<int, float>
     */
    private function parseFloatList(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_map(static fn (string $item): float => (float) trim($item), explode(',', $value));
    }

    /**
     * @return array<int, int>
     */
    private function parseIntegerList(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_map(static fn (string $item): int => max(40, (int) trim($item)), explode(',', $value));
    }

    private function getMatchingOptionLabel(int $position): string
    {
        if ($position >= 1 && $position <= 26) {
            return \chr(64 + $position);
        }

        return (string) $position;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     */
    private function getTotalScore(array $questions): float
    {
        $total = 0.0;
        foreach ($questions as $question) {
            if (\in_array((int) ($question['type'] ?? 0), self::STRUCTURAL_CONTENT_TYPES, true)) {
                continue;
            }

            $total += (float) ($question['score'] ?? 0.0);
        }

        return $total;
    }

    private function formatDate(?DateTimeInterface $date): ?string
    {
        if (null === $date) {
            return null;
        }

        return $date->format(DateTimeInterface::ATOM);
    }

    private function getQuestionTypeLabel(int $type): string
    {
        return match ($type) {
            1 => 'Unique answer',
            2 => 'Multiple answer',
            3 => 'Fill in blanks',
            4 => 'Matching',
            5 => 'Open question',
            6 => 'Hotspot',
            8 => 'Hotspot delineation',
            9 => 'Exact Selection',
            10 => 'Unique answer with unknown',
            11 => 'Multiple answer true/false',
            12 => 'Multiple answer combination true/false',
            13 => 'Oral expression',
            14 => 'Global multiple answer',
            15 => 'Media question',
            16 => 'Calculated answer',
            17 => 'Unique answer with images',
            18 => 'Sequence ordering',
            19 => 'Matching draggable',
            20 => 'Annotation',
            21 => 'Reading comprehension',
            22 => 'Multiple answer true/false with degree of certainty',
            23 => 'Upload answer',
            30 => 'Answer in Office document',
            24 => 'Matching combination',
            25 => 'Matching draggable combination',
            26 => 'Hotspot combination',
            27 => 'Fill in blanks combination',
            28 => 'Multiple answer dropdown combination',
            29 => 'Multiple answer dropdown',
            31 => 'Page break',
            default => 'Question',
        };
    }

    private function isEmbeddedRuntimeWithoutLearnpathItem(Request $request): bool
    {
        if ('learnpath' !== $request->query->getString('origin') || !$request->query->getBoolean('embedded')) {
            return false;
        }

        return $request->query->getInt('learnpath_id') <= 0
            && $request->query->getInt('lp_id') <= 0
            && $request->query->getInt('learnpath_item_id') <= 0
            && $request->query->getInt('lp_item_id') <= 0
            && $request->query->getInt('item_id') <= 0
            && $request->query->getInt('learnpath_item_view_id') <= 0
            && $request->query->getInt('lp_item_view_id') <= 0;
    }

    /**
     * @return array<string, string>
     */
    private function getLegacyUrls(Operation $operation, CQuiz $quiz, Course $course, ?Session $session, Request $request): array
    {
        $baseParams = [
            'exerciseId' => (int) $quiz->getIid(),
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'gid' => (int) $this->cidReqHelper->getGroupId(),
            'legacy' => 1,
        ];

        foreach (
            [
                'origin',
                'learnpath_id',
                'learnpath_item_id',
                'learnpath_item_view_id',
                'lp_id',
                'lp_init',
                'item_id',
                'returnToLp',
                'embedded',
                'gradebook',
                'isStudentView',
                'preview',
                'attemptId',
            ] as $key
        ) {
            $value = $request->query->get($key);
            if (null !== $value && '' !== (string) $value) {
                $baseParams[$key] = (string) $value;
            }
        }

        if ($this->isEmbeddedRuntimeWithoutLearnpathItem($request)) {
            $baseParams['origin'] = 'embeddable';
            unset(
                $baseParams['learnpath_id'],
                $baseParams['learnpath_item_id'],
                $baseParams['learnpath_item_view_id'],
                $baseParams['lp_id'],
                $baseParams['lp_init'],
                $baseParams['item_id'],
                $baseParams['returnToLp'],
            );
        }

        return [
            'overview' => '/main/exercise/overview.php?'.http_build_query($baseParams),
            'show' => '/main/exercise/exercise_show.php?'.http_build_query($baseParams),
            'submit' => '/main/exercise/exercise_submit.php?'.http_build_query($baseParams),
            'results' => '/main/exercise/exercise_report.php?'.http_build_query($baseParams),
            'list' => '/main/exercise/exercise.php?'.http_build_query($baseParams),
        ];
    }
}
