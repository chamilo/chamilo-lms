<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseRuntimeResult;
use Chamilo\CoreBundle\Entity\AttemptFile;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ExerciseDraggableAnswerHelper;
use Chamilo\CoreBundle\Helpers\ExerciseLearnpathVisibilityHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Repository\TrackEExerciseRepository;
use Chamilo\CoreBundle\Service\Exercise\ExerciseCertificateManager;
use Chamilo\CoreBundle\Service\Exercise\ExerciseRuntimeResultEmailService;
use Chamilo\CoreBundle\Service\Exercise\SelectWordsQuestion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizDestinationResult;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestionOption;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Security as LegacySecurity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use Webit\Util\EvalMath\EvalMath;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const STUDENT;

/**
 * Read-only provider for migrated exercise runtime result/review data.
 *
 * @implements ProviderInterface<ExerciseRuntimeResult>
 */
final readonly class ExerciseRuntimeResultProvider implements ProviderInterface
{
    private const STATUS_COMPLETED = 'completed';
    private const STATUS_LEGACY_COMPLETED = '';
    private const ANNOTATION = 20;
    private const ANSWER_IN_OFFICE_DOC = 30;
    private const HOTSPOT_DELINEATION = 8;
    private const DRAGGABLE = 18;
    private const VISIBILITY_PUBLISHED = 2;
    private const LP_ITEM_TYPE_QUIZ = 'quiz';
    private const FEEDBACK_TYPE_DIRECT = 1;
    private const FEEDBACK_TYPE_EXAM = 2;
    private const RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS = 0;
    private const RESULT_NO_SCORE_AND_EXPECTED_ANSWERS = 1;
    private const RESULT_SHOW_SCORE_ONLY = 2;
    private const RESULT_SHOW_FINAL_SCORE_ONLY_WITH_CATEGORIES = 3;
    private const RESULT_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT = 4;
    private const RESULT_DONT_SHOW_SCORE_ONLY_IF_USER_FINISHES_ATTEMPTS_SHOW_ALWAYS_FEEDBACK = 5;
    private const RESULT_RANKING = 6;
    private const RESULT_SHOW_ONLY_IN_CORRECT_ANSWER = 7;
    private const RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS_AND_RANKING = 8;
    private const RESULT_RADAR = 9;
    private const RESULT_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT_NO_FEEDBACK = 10;

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private ResourceNodeRepository $resourceNodeRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private ExerciseLearnpathVisibilityHelper $exerciseLearnpathVisibilityHelper,
        private ExerciseCertificateManager $exerciseCertificateManager,
        private ExerciseRuntimeResultEmailService $resultEmailService,
        private TrackEExerciseRepository $trackEExerciseRepository,
        private AiDisclosureHelper $aiDisclosureHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseRuntimeResult
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : 0;
        $attemptId = isset($uriVariables['attemptId']) ? (int) $uriVariables['attemptId'] : 0;
        if ($exerciseId <= 0 || $attemptId <= 0) {
            throw new BadRequestHttpException('A valid exercise and attempt are required.');
        }

        // Membership in the current course is already settled by the operation's own security
        // expression, which runs before this provider.
        //
        // tutor: true restores the course tutor, whom result.php reached through its
        // api_is_course_tutor() term. Same criterion as TrackEExerciseVoter.
        $canManage = $this->isAllowedToEditHelper->check(tutor: true, coach: true);

        $quiz = $this->getExerciseFromCurrentContext($exerciseId, $course, $session, $canManage);
        $attempt = $this->getAttempt($attemptId, $quiz, $course, $session, $canManage);
        if (!$this->isCompletedAttempt($attempt)) {
            throw new BadRequestHttpException('The requested attempt has not been completed yet.');
        }

        $questionIds = $this->parseQuestionIds((string) $attempt->getDataTracking());
        if ([] === $questionIds) {
            $questionIds = $this->getExerciseQuestionIds($quiz);
        }

        $rowsByQuestion = $this->getAttemptRowsByQuestion((int) $attempt->getExeId());
        $questionIds = $this->normalizeResultQuestionIds($quiz, $questionIds, $rowsByQuestion);
        $pendingQuestionIds = $this->parseQuestionIds((string) $attempt->getQuestionsToCheck());
        $isReviewMode = $this->isReviewMode($attempt, $canManage, $request);
        $isLastAllowedAttempt = $this->isLastAllowedAttempt($quiz, $attempt, $course, $session);
        $visibility = $this->getResultVisibility($quiz, $isLastAllowedAttempt);
        if ($canManage) {
            $visibility = $this->getManagerResultVisibility($visibility);
        }
        $visibility['isReviewMode'] = $isReviewMode;
        // A teacher correcting someone else's attempt needs the title and the type to know which question
        // it is and how to grade it, but sees them hidden in their own preview, as the learner does
        if ($isReviewMode) {
            $visibility['showQuestionTitle'] = true;
            $visibility['showQuestionType'] = true;
        }

        $categoryScores = $this->getCategoryScores($questionIds, $rowsByQuestion, $attempt, $visibility);

        $questions = [];
        if ($canManage || true === ($visibility['showQuestionDetails'] ?? false)) {
            $questions = $this->getQuestions($operation, $quiz, $questionIds, $rowsByQuestion, $visibility, $pendingQuestionIds, $canManage, $isReviewMode);
            if (
                true === ($visibility['hideCorrectAnsweredQuestions'] ?? false)
                && true === ($visibility['showQuestionScore'] ?? false)
            ) {
                $questions = array_values(array_filter(
                    $questions,
                    static fn (array $question): bool => true !== ($question['isCorrect'] ?? false)
                ));
            }
        }

        $response = new ExerciseRuntimeResult();
        $response->exerciseId = $exerciseId;
        $response->attemptId = $attemptId;
        $response->title = $quiz->getTitle();
        $response->description = (string) $quiz->getDescription();
        $response->attempt = $this->normalizeAttempt($attempt, $quiz, $visibility);
        $response->visibility = $visibility;
        $response->questions = $questions;
        $response->categoryScores = $categoryScores;
        $response->ranking = true === ($visibility['showRanking'] ?? false)
            ? $this->getRanking($quiz, $course, $session, $attempt)
            : [];
        $response->finalActions = $this->getFinalActions($quiz, $attempt, $course, $session, $isReviewMode);
        $response->aiCorrection = $this->getAiCorrectionConfiguration($canManage && $isReviewMode);
        $response->progressiveAdaptiveResult = $this->getProgressiveAdaptiveResult($attempt);
        $response->correctionHistory = $canManage ? $this->getCorrectionHistory($attempt, $questions) : [];
        $response->canManage = $canManage;
        $currentUser = $this->security->getUser();
        if ($canManage && $isReviewMode && $currentUser instanceof User) {
            $response->correctionNotificationContent = $this->resultEmailService->getCorrectionNotificationContent(
                $attempt,
                $quiz,
                $course,
                $session,
                $currentUser,
                $request,
            );
        }
        // The attempt's owner, not the viewer: a teacher reviewing (canManage) must see the
        // learner's own certificate, never one issued to themselves.
        $response->certificate = $this->exerciseCertificateManager->getExistingCertificate(
            $quiz,
            $course,
            $session,
            $attempt->getUser(),
        );

        return $response;
    }

    /**
     * Read-only PDF data for an attempt selected by the administrative export controller.
     * Never used by the learner result API; the caller validates course, session and portal scope.
     */
    public function provideForAdministrativeExport(Operation $operation, CQuiz $quiz, TrackEExercise $attempt): ExerciseRuntimeResult
    {
        if (!$this->security->isGranted('ROLE_SESSION_MANAGER') || $attempt->getQuiz()?->getIid() !== $quiz->getIid()) {
            throw new AccessDeniedHttpException('You are not allowed to export this attempt.');
        }

        $questionIds = $this->parseQuestionIds((string) $attempt->getDataTracking());
        if ([] === $questionIds) {
            $questionIds = $this->getExerciseQuestionIds($quiz);
        }
        $rowsByQuestion = $this->getAttemptRowsByQuestion((int) $attempt->getExeId());
        $questionIds = $this->normalizeResultQuestionIds($quiz, $questionIds, $rowsByQuestion);
        $visibility = $this->getManagerResultVisibility($this->getResultVisibility($quiz, true));
        $visibility['isReviewMode'] = true;
        $visibility['showQuestionTitle'] = true;
        $visibility['showQuestionType'] = true;
        $visibility['hideCorrectAnsweredQuestions'] = false;

        $result = new ExerciseRuntimeResult();
        $result->exerciseId = (int) $quiz->getIid();
        $result->attemptId = (int) $attempt->getExeId();
        $result->title = $quiz->getTitle();
        $result->description = (string) $quiz->getDescription();
        $result->visibility = $visibility;
        $result->attempt = $this->normalizeAttempt($attempt, $quiz, $visibility);
        if (!$this->isCompletedAttempt($attempt)) {
            $result->attempt['status'] = $attempt->getStatus();
            $result->attempt['completedAt'] = null;
            $result->attempt['passed'] = null;
            $result->attempt['textWhenFinished'] = '';
            $result->attempt['scoreIsPartial'] = true;
        }
        $result->questions = [] === $questionIds ? [] : $this->getQuestions(
            $operation,
            $quiz,
            $questionIds,
            $rowsByQuestion,
            $visibility,
            $this->parseQuestionIds((string) $attempt->getQuestionsToCheck()),
            true,
            true,
        );

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     *
     * @return array<int, array<string, mixed>>
     */
    private function getCorrectionHistory(TrackEExercise $attempt, array $questions): array
    {
        $attemptId = (int) $attempt->getExeId();
        if ($attemptId <= 0) {
            return [];
        }

        $questionTitles = [];
        foreach ($questions as $question) {
            $questionId = (int) ($question['id'] ?? 0);
            if ($questionId <= 0) {
                continue;
            }

            $questionTitles[$questionId] = (string) ($question['title'] ?? $question['question'] ?? '');
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    taq.id,
                    taq.question_id,
                    taq.marks,
                    taq.teacher_comment,
                    taq.insert_date,
                    taq.author,
                    u.firstname,
                    u.lastname
                FROM track_e_attempt_qualify taq
                LEFT JOIN user u ON u.id = taq.author
                WHERE taq.exe_id = :attemptId
                ORDER BY taq.insert_date ASC, taq.id ASC
            SQL,
            [
                'attemptId' => $attemptId,
            ]
        );

        $items = [];
        foreach ($rows as $row) {
            $questionId = (int) ($row['question_id'] ?? 0);
            $firstName = trim((string) ($row['firstname'] ?? ''));
            $lastName = trim((string) ($row['lastname'] ?? ''));
            $authorName = trim($firstName.' '.$lastName);

            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'questionId' => $questionId,
                'questionTitle' => $questionTitles[$questionId] ?? '',
                'marks' => (float) ($row['marks'] ?? 0),
                'teacherComment' => (string) ($row['teacher_comment'] ?? ''),
                'authorId' => (int) ($row['author'] ?? 0),
                'authorName' => $authorName,
                'isOriginalValue' => (int) ($row['author'] ?? 0) <= 0,
                'insertedAt' => $this->formatNullableDate($row['insert_date'] ?? null),
            ];
        }

        return $items;
    }

    private function formatNullableDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        $rawValue = trim((string) $value);
        if ('' === $rawValue) {
            return null;
        }

        try {
            return (new DateTimeImmutable($rawValue))->format(DateTimeInterface::ATOM);
        } catch (Throwable) {
            return $rawValue;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getProgressiveAdaptiveResult(TrackEExercise $attempt): array
    {
        $destinationResult = $this->entityManager->getRepository(CQuizDestinationResult::class)->findOneBy([
            'exe' => $attempt,
        ]);

        if (!$destinationResult instanceof CQuizDestinationResult) {
            return [];
        }

        return [
            'achievedLevel' => $destinationResult->getAchievedLevel(),
            'hash' => $destinationResult->getHash(),
        ];
    }

    private function isReviewMode(TrackEExercise $attempt, bool $canManage, Request $request): bool
    {
        if (!$canManage) {
            return false;
        }

        if ('1' === (string) $request->query->get('review', '') || 'review' === strtolower((string) $request->query->get('mode', ''))) {
            return true;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return false;
        }

        return (int) $attempt->getUser()->getId() !== (int) $user->getId();
    }

    /**
     * @return array<string, mixed>
     */
    private function getAiCorrectionConfiguration(bool $canManage): array
    {
        $helpersEnabled = $this->isSettingEnabled('ai_helpers.enable_ai_helpers');
        $openAnswersGraderEnabled = $this->isSettingEnabled('ai_helpers.open_answers_grader');

        return [
            'enabled' => $canManage && $helpersEnabled && $openAnswersGraderEnabled,
            'helpersEnabled' => $helpersEnabled,
            'openAnswersGraderEnabled' => $openAnswersGraderEnabled,
        ];
    }

    private function isSettingEnabled(string $settingName): bool
    {
        $value = $this->settingsManager->getSetting($settingName, true);

        if (true === $value || 1 === $value) {
            return true;
        }

        $normalized = strtolower(trim((string) $value));

        return \in_array($normalized, ['1', 'true', 'yes', 'on'], true);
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
            if (self::VISIBILITY_PUBLISHED !== $visibility
                && !$this->exerciseLearnpathVisibilityHelper->isVisibleThroughLearnpath($quiz, $course, $session)
            ) {
                throw new AccessDeniedHttpException('The requested exercise is not visible.');
            }
        }

        return $quiz;
    }

    private function getAttempt(int $attemptId, CQuiz $quiz, Course $course, ?Session $session, bool $canManage): TrackEExercise
    {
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
        if (!$attempt instanceof TrackEExercise) {
            throw new NotFoundHttpException('The requested attempt was not found.');
        }

        return $attempt;
    }

    private function isCompletedAttempt(TrackEExercise $attempt): bool
    {
        return \in_array(
            (string) $attempt->getStatus(),
            [self::STATUS_LEGACY_COMPLETED, self::STATUS_COMPLETED],
            true,
        );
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

    /**
     * @return array<int, int>
     */
    private function getExerciseQuestionIds(CQuiz $quiz): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(relQuestion.question) AS questionId')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->orderBy('relQuestion.questionOrder', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        $questionIds = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $questionId = (int) ($row['questionId'] ?? 0);
            if ($questionId > 0) {
                $questionIds[] = $questionId;
            }
        }

        return $questionIds;
    }

    /**
     * Direct feedback/adaptive exercises can end before visiting every question.
     * Result details must only show questions that were actually reached by the learner.
     *
     * @param array<int, int>                       $questionIds
     * @param array<int, array<int, TrackEAttempt>> $rowsByQuestion
     *
     * @return array<int, int>
     */
    private function normalizeResultQuestionIds(CQuiz $quiz, array $questionIds, array $rowsByQuestion): array
    {
        if (self::FEEDBACK_TYPE_DIRECT !== (int) $quiz->getFeedbackType()) {
            return $questionIds;
        }

        $answeredQuestionIds = array_map('intval', array_keys($rowsByQuestion));
        if ([] === $answeredQuestionIds) {
            return $questionIds;
        }

        return array_values(array_filter(
            $questionIds,
            static fn (int $questionId): bool => \in_array($questionId, $answeredQuestionIds, true)
        ));
    }

    /**
     * @return array<int, array<int, TrackEAttempt>>
     */
    private function getAttemptRowsByQuestion(int $attemptId): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('attemptRow')
            ->from(TrackEAttempt::class, 'attemptRow')
            ->andWhere('IDENTITY(attemptRow.trackExercise) = :attemptId')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->orderBy('attemptRow.questionId', 'ASC')
            ->addOrderBy('attemptRow.position', 'ASC')
            ->addOrderBy('attemptRow.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $groupedRows = [];
        foreach ($rows as $row) {
            if (!$row instanceof TrackEAttempt) {
                continue;
            }

            $questionId = (int) $row->getQuestionId();
            if ($questionId <= 0) {
                continue;
            }

            $groupedRows[$questionId][] = $row;
        }

        return $groupedRows;
    }

    /**
     * @return array<string, mixed>
     */
    private function getResultVisibility(CQuiz $quiz, bool $isLastAllowedAttempt): array
    {
        $resultsDisabled = (int) $quiz->getResultsDisabled();
        $feedbackType = (int) $quiz->getFeedbackType();
        $pageResultConfiguration = $this->normalizePageResultConfiguration($quiz->getPageResultConfiguration());

        $showScore = self::RESULT_NO_SCORE_AND_EXPECTED_ANSWERS !== $resultsDisabled;
        if (
            self::RESULT_DONT_SHOW_SCORE_ONLY_IF_USER_FINISHES_ATTEMPTS_SHOW_ALWAYS_FEEDBACK === $resultsDisabled
            && !$isLastAllowedAttempt
        ) {
            $showScore = false;
        }

        $showQuestionDetails = !\in_array($resultsDisabled, [
            self::RESULT_NO_SCORE_AND_EXPECTED_ANSWERS,
            self::RESULT_SHOW_SCORE_ONLY,
            self::RESULT_SHOW_FINAL_SCORE_ONLY_WITH_CATEGORIES,
            self::RESULT_RANKING,
            self::RESULT_RADAR,
        ], true);

        $showExpectedAnswers = match ($resultsDisabled) {
            self::RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS,
            self::RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS_AND_RANKING,
            self::RESULT_SHOW_ONLY_IN_CORRECT_ANSWER => true,
            self::RESULT_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT,
            self::RESULT_DONT_SHOW_SCORE_ONLY_IF_USER_FINISHES_ATTEMPTS_SHOW_ALWAYS_FEEDBACK,
            self::RESULT_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT_NO_FEEDBACK => $isLastAllowedAttempt,
            default => false,
        };

        $showOnlyCorrectAnswers = self::RESULT_SHOW_ONLY_IN_CORRECT_ANSWER === $resultsDisabled;
        $showFeedback = self::FEEDBACK_TYPE_EXAM !== $feedbackType && match ($resultsDisabled) {
            self::RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS,
            self::RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS_AND_RANKING,
            self::RESULT_SHOW_ONLY_IN_CORRECT_ANSWER => $showExpectedAnswers,
            self::RESULT_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT => $showExpectedAnswers,
            self::RESULT_DONT_SHOW_SCORE_ONLY_IF_USER_FINISHES_ATTEMPTS_SHOW_ALWAYS_FEEDBACK,
            self::RESULT_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT_NO_FEEDBACK => true,
            default => false,
        };

        // Applied after the feedback: in 1.11 this option only hides the expected answers
        // column, the teacher's comments stay visible.
        if (true === $pageResultConfiguration['hideExpectedAnswers']) {
            $showExpectedAnswers = false;
            // The correct-answers-only mode would disclose the answer key by filtering
            // the choices even without their correctness flags. Keep the global score,
            // but omit question details when these two settings conflict.
            if ($showOnlyCorrectAnswers) {
                $showQuestionDetails = false;
            }
        }

        $showQuestionScore = $showScore
            && $showQuestionDetails
            && false === $pageResultConfiguration['hideQuestionScore']
            && !$showOnlyCorrectAnswers;

        return [
            'resultsDisabled' => $resultsDisabled,
            'feedbackType' => $feedbackType,
            'reviewAnswers' => 1 === (int) $quiz->getReviewAnswers(),
            'saveCorrectAnswers' => (int) ($quiz->getSaveCorrectAnswers() ?? 0),
            'showScore' => $showScore,
            'showTotalScore' => $showScore && false === $pageResultConfiguration['hideTotalScore'],
            'showQuestionScore' => $showQuestionScore,
            'showQuestionStatus' => $showQuestionScore,
            'hideQuestionStatusLabel' => $this->isSettingEnabled('exercise.exercise_hide_label'),
            'showQuestionDetails' => $showQuestionDetails,
            'showQuestionTitle' => !$quiz->isHideQuestionTitle(),
            'showQuestionType' => !$quiz->isHideQuestionType(),
            'showCorrections' => $showExpectedAnswers,
            'showExpectedAnswers' => $showExpectedAnswers,
            'showStudentAnswers' => !$showOnlyCorrectAnswers,
            'showOnlyCorrectAnswers' => $showOnlyCorrectAnswers,
            'showFeedback' => $showFeedback,
            'hideCorrectAnsweredQuestions' => $pageResultConfiguration['hideCorrectAnsweredQuestions'],
            'showCategoryTable' => false === $pageResultConfiguration['hideCategoryTable'],
            'showRanking' => \in_array($resultsDisabled, [
                self::RESULT_RANKING,
                self::RESULT_SHOW_SCORE_AND_EXPECTED_ANSWERS_AND_RANKING,
            ], true),
            'showRadar' => self::RESULT_RADAR === $resultsDisabled,
            'isLastAllowedAttempt' => $isLastAllowedAttempt,
            'pageResultConfiguration' => $pageResultConfiguration,
            'showUserInfo' => !$this->isSettingEnabled('exercise.hide_user_info_in_quiz_result'),
            'showResultAnswersReport' => $this->isSettingEnabled('exercise.quiz_results_answers_report'),
            'showExpectedChoice' => $this->isSettingEnabled('exercise.show_exercise_expected_choice'),
        ];
    }

    /**
     * @param array<string, mixed> $visibility
     *
     * @return array<string, mixed>
     */
    private function getManagerResultVisibility(array $visibility): array
    {
        $visibility['showScore'] = true;
        $visibility['showTotalScore'] = true;
        $visibility['showQuestionScore'] = true;
        $visibility['showQuestionStatus'] = true;
        $visibility['showQuestionDetails'] = true;
        $visibility['showCorrections'] = true;
        $visibility['showExpectedAnswers'] = true;
        $visibility['showStudentAnswers'] = true;
        $visibility['showOnlyCorrectAnswers'] = false;
        $visibility['showFeedback'] = true;

        return $visibility;
    }

    /**
     * @param array<string, mixed> $configuration
     *
     * @return array<string, bool>
     */
    private function normalizePageResultConfiguration(array $configuration): array
    {
        return [
            'hideExpectedAnswers' => $this->isEnabledPageResultFlag($configuration, 'hideExpectedAnswers', 'hide_expected_answer'),
            'hideTotalScore' => $this->isEnabledPageResultFlag($configuration, 'hideTotalScore', 'hide_total_score'),
            'hideQuestionScore' => $this->isEnabledPageResultFlag($configuration, 'hideQuestionScore', 'hide_question_score'),
            'hideCategoryTable' => $this->isEnabledPageResultFlag($configuration, 'hideCategoryTable', 'hide_category_table'),
            'hideCorrectAnsweredQuestions' => $this->isEnabledPageResultFlag($configuration, 'hideCorrectAnsweredQuestions', 'hide_correct_answered_questions'),
        ];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function isEnabledPageResultFlag(array $configuration, string $camelKey, string $legacyKey): bool
    {
        $value = $configuration[$camelKey] ?? $configuration[$legacyKey] ?? false;

        return true === $value || 1 === $value || '1' === (string) $value || 'on' === strtolower((string) $value);
    }

    private function isLastAllowedAttempt(CQuiz $quiz, TrackEExercise $attempt, Course $course, ?Session $session): bool
    {
        $maxAttempt = (int) $quiz->getMaxAttempt();
        if ($maxAttempt <= 0) {
            return false;
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(completedAttempt.exeId)')
            ->from(TrackEExercise::class, 'completedAttempt')
            ->andWhere('IDENTITY(completedAttempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(completedAttempt.course) = :courseId')
            ->andWhere('IDENTITY(completedAttempt.user) = :userId')
            ->andWhere('(completedAttempt.status = :legacyCompletedStatus OR completedAttempt.status = :completedStatus)')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $attempt->getUser()->getId(), Types::INTEGER)
            ->setParameter('legacyCompletedStatus', self::STATUS_LEGACY_COMPLETED, Types::STRING)
            ->setParameter('completedStatus', self::STATUS_COMPLETED, Types::STRING)
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(completedAttempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('completedAttempt.session IS NULL');
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult() >= $maxAttempt;
    }

    /**
     * @param array<string, mixed> $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeAttempt(TrackEExercise $attempt, CQuiz $quiz, array $visibility): array
    {
        $score = (float) $attempt->getScore();
        $maxScore = (float) $attempt->getMaxScore();
        $percentage = $maxScore > 0.0 ? round(($score / $maxScore) * 100, 2) : 0.0;
        $passPercentage = (int) ($quiz->getPassPercentage() ?? 0);
        $hasPassPercentage = $passPercentage > 0;
        $passed = $hasPassPercentage ? $percentage >= (float) $passPercentage : null;
        $questionsToCheck = $this->parseQuestionIds((string) $attempt->getQuestionsToCheck());

        return [
            'attemptId' => (int) $attempt->getExeId(),
            'status' => self::STATUS_COMPLETED,
            'aiAssisted' => $this->shouldDiscloseAiCorrection((int) $attempt->getExeId(), $visibility),
            'score' => true === ($visibility['showTotalScore'] ?? false) ? $score : null,
            'maxScore' => true === ($visibility['showTotalScore'] ?? false) ? $maxScore : null,
            'percentage' => true === ($visibility['showTotalScore'] ?? false) ? $percentage : null,
            'passPercentage' => $hasPassPercentage ? $passPercentage : null,
            'passed' => true === ($visibility['showTotalScore'] ?? false) ? $passed : null,
            'startedAt' => $attempt->getStartDate()->format(DateTimeInterface::ATOM),
            'completedAt' => $attempt->getExeDate()->format(DateTimeInterface::ATOM),
            'duration' => (int) $attempt->getExeDuration(),
            'questionsToCheck' => $questionsToCheck,
            'scoreIsPartial' => self::STATUS_COMPLETED === (string) $attempt->getStatus() && [] !== $questionsToCheck,
            'textWhenFinished' => $this->getFinishedText($quiz, $passed),
        ];
    }

    /**
     * @param array<string, mixed> $visibility
     */
    private function shouldDiscloseAiCorrection(int $attemptId, array $visibility): bool
    {
        // Do not expose the disclosure when the exercise hides both grades and feedback.
        $showsCorrection = true === ($visibility['showTotalScore'] ?? false)
            || true === ($visibility['showQuestionScore'] ?? false)
            || (true === ($visibility['showQuestionDetails'] ?? false) && true === ($visibility['showFeedback'] ?? false));

        return $showsCorrection && $this->aiDisclosureHelper->shouldShowAiBadge('track_exercise', $attemptId);
    }

    private function getFinishedText(CQuiz $quiz, ?bool $passed): string
    {
        $text = false === $passed && '' !== (string) $quiz->getTextWhenFinishedFailure()
            ? (string) $quiz->getTextWhenFinishedFailure()
            : (string) $quiz->getTextWhenFinished();

        return $this->sanitizeFinishedText($text);
    }

    private function sanitizeFinishedText(string $text): string
    {
        $text = trim($text);
        if ('' === $text) {
            return '';
        }

        $allowedTags = $this->isSettingEnabled('exercise.exercise_result_end_text_html_strict_filtering')
            ? '<p><br><strong><b><em><i><u><ul><ol><li><a><blockquote><span><div><h1><h2><h3><h4><h5><h6><table><thead><tbody><tr><th><td>>'
            : '<p><br><strong><b><em><i><u><ul><ol><li><a><blockquote>>';

        $text = (string) preg_replace(
            '/<(script|iframe|object|embed|form|input|button|textarea|select)\b[^>]*>.*?<\/\1>/is',
            '',
            $text
        );
        $text = (string) preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text);
        $text = (string) preg_replace('/(href|src)\s*=\s*("|\')\s*javascript:[^"\']*("|\')/i', '$1="#"', $text);

        return strip_tags($text, $allowedTags);
    }

    /**
     * @param array<int, int>                       $questionIds
     * @param array<int, array<int, TrackEAttempt>> $rowsByQuestion
     * @param array<string, mixed>                  $visibility
     *
     * @return array<int, array<string, mixed>>
     */
    private function getCategoryScores(array $questionIds, array $rowsByQuestion, TrackEExercise $attempt, array $visibility): array
    {
        if ([] === $questionIds || true !== ($visibility['showScore'] ?? false) || true !== ($visibility['showCategoryTable'] ?? false)) {
            return [];
        }

        $questionsById = $this->getQuestionsById($questionIds);
        $categoryRows = [];
        $noneRow = null;
        $hasNamedCategory = false;

        foreach ($questionIds as $questionId) {
            $question = $questionsById[$questionId] ?? null;
            if (!$question instanceof CQuizQuestion || $this->isStructuralContentQuestion($question)) {
                continue;
            }

            $score = $this->getQuestionScore($rowsByQuestion[$questionId] ?? []);
            $maxScore = $this->getQuestionMaxScore($question);
            if (0.0 === $score && 0.0 === $maxScore) {
                continue;
            }

            $categories = $question->getCategories();
            if (0 === $categories->count()) {
                if (null === $noneRow) {
                    $noneRow = [
                        'categoryId' => null,
                        'title' => '',
                        'labelKey' => 'None',
                        'score' => 0.0,
                        'maxScore' => 0.0,
                    ];
                }

                $noneRow['score'] += $score;
                $noneRow['maxScore'] += $maxScore;

                continue;
            }

            foreach ($categories as $category) {
                if (!$category instanceof CQuizQuestionCategory || null === $category->getIid()) {
                    continue;
                }

                $categoryId = (int) $category->getIid();
                if (!isset($categoryRows[$categoryId])) {
                    $categoryRows[$categoryId] = [
                        'categoryId' => $categoryId,
                        'title' => $category->getTitle(),
                        'labelKey' => null,
                        'score' => 0.0,
                        'maxScore' => 0.0,
                    ];
                }

                $categoryRows[$categoryId]['score'] += $score;
                $categoryRows[$categoryId]['maxScore'] += $maxScore;
                $hasNamedCategory = true;
            }
        }

        if (!$hasNamedCategory) {
            return [];
        }

        uasort($categoryRows, static function (array $left, array $right): int {
            return strcasecmp((string) ($left['title'] ?? ''), (string) ($right['title'] ?? ''));
        });

        $rows = [];
        foreach ($categoryRows as $row) {
            $rows[] = $this->normalizeCategoryScoreRow($row);
        }

        if (null !== $noneRow && (float) ($noneRow['maxScore'] ?? 0.0) > 0.0) {
            $rows[] = $this->normalizeCategoryScoreRow($noneRow);
        }

        $rows[] = $this->normalizeCategoryScoreRow([
            'categoryId' => null,
            'title' => '',
            'labelKey' => 'Total',
            'score' => (float) $attempt->getScore(),
            'maxScore' => (float) $attempt->getMaxScore(),
            'isTotal' => true,
        ]);

        return $rows;
    }

    /**
     * @param array<int, int> $questionIds
     *
     * @return array<int, CQuizQuestion>
     */
    private function getQuestionsById(array $questionIds): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('question')
            ->addSelect('category')
            ->from(CQuizQuestion::class, 'question')
            ->leftJoin('question.categories', 'category')
            ->andWhere('question.iid IN (:questionIds)')
            ->setParameter('questionIds', $questionIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        $questions = [];
        foreach ($rows as $row) {
            if (!$row instanceof CQuizQuestion || null === $row->getIid()) {
                continue;
            }

            $questions[(int) $row->getIid()] = $row;
        }

        return $questions;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function normalizeCategoryScoreRow(array $row): array
    {
        $score = (float) ($row['score'] ?? 0.0);
        $maxScore = (float) ($row['maxScore'] ?? 0.0);

        return [
            'categoryId' => isset($row['categoryId']) ? (int) $row['categoryId'] : null,
            'title' => (string) ($row['title'] ?? ''),
            'labelKey' => isset($row['labelKey']) ? (string) $row['labelKey'] : null,
            'score' => $score,
            'maxScore' => $maxScore,
            'percentage' => $maxScore > 0.0 ? round(($score / $maxScore) * 100, 2) : 0.0,
            'isTotal' => true === ($row['isTotal'] ?? false),
        ];
    }

    /**
     * @param array<int, int>                       $questionIds
     * @param array<int, array<int, TrackEAttempt>> $rowsByQuestion
     * @param array<string, mixed>                  $visibility
     * @param array<int, int>                       $pendingQuestionIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function getQuestions(Operation $operation, CQuiz $quiz, array $questionIds, array $rowsByQuestion, array $visibility, array $pendingQuestionIds, bool $canManage, bool $isReviewMode): array
    {
        $relations = $this->entityManager->createQueryBuilder()
            ->select('relQuestion')
            ->addSelect('question')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->andWhere('IDENTITY(relQuestion.question) IN (:questionIds)')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('questionIds', $questionIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        $questions = [];
        foreach ($relations as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (null === $question->getIid()) {
                continue;
            }

            $questionId = (int) $question->getIid();
            $questions[$questionId] = $this->normalizeQuestion(
                $operation,
                $question,
                $rowsByQuestion[$questionId] ?? [],
                $visibility,
                \in_array($questionId, $pendingQuestionIds, true),
                $canManage,
                $isReviewMode,
            );
        }

        $orderedQuestions = [];
        foreach ($questionIds as $position => $questionId) {
            if (!isset($questions[$questionId])) {
                continue;
            }

            $question = $questions[$questionId];
            $question['position'] = $position + 1;
            $orderedQuestions[] = $question;
        }

        return $orderedQuestions;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeQuestion(Operation $operation, CQuizQuestion $question, array $rows, array $visibility, bool $pendingCorrection, bool $canManage, bool $isReviewMode): array
    {
        $questionScore = $this->getQuestionScore($rows);
        $maxScore = $this->getQuestionMaxScore($question);
        $requiresManualCorrection = $this->requiresManualCorrection($question);
        $isStructuralContent = $this->isStructuralContentQuestion($question);
        $isCorrect = $maxScore > 0 ? $questionScore >= $maxScore : $questionScore > 0;
        if ($isStructuralContent || ($requiresManualCorrection && $pendingCorrection)) {
            $isCorrect = null;
        }
        $showQuestionCorrection = $this->shouldShowQuestionCorrection($rows, $visibility, true === $isCorrect);
        $feedback = $this->getQuestionFeedback($question, $visibility, $showQuestionCorrection, true === $isCorrect);
        if ($this->shouldHideManualCorrectionFeedback($requiresManualCorrection, $pendingCorrection, $questionScore)) {
            $feedback = null;
        }

        return [
            'id' => (int) $question->getIid(),
            'title' => $question->getQuestion(),
            'description' => (string) $question->getDescription(),
            'type' => (int) $question->getType(),
            'typeLabel' => SelectWordsQuestion::isMarked($question) ? SelectWordsQuestion::LABEL : $this->getQuestionTypeLabel((int) $question->getType()),
            'position' => 0,
            'parentId' => (int) ($question->getParentMediaId() ?? 0),
            'parent' => $this->normalizeParentMediaQuestion($question),
            'score' => !$isStructuralContent && true === ($visibility['showQuestionScore'] ?? false) ? $questionScore : null,
            'maxScore' => !$isStructuralContent && true === ($visibility['showQuestionScore'] ?? false) ? $maxScore : null,
            'isCorrect' => !$isStructuralContent && true === ($visibility['showQuestionStatus'] ?? false) ? $isCorrect : null,
            'requiresManualCorrection' => $requiresManualCorrection,
            'pendingCorrection' => $pendingCorrection,
            'canCorrect' => $isReviewMode && $canManage && $requiresManualCorrection,
            'canRecordTeacherAudio' => $isReviewMode && $canManage && $requiresManualCorrection
                && 'true' === $this->settingsManager->getSetting('exercise.allow_teacher_comment_audio', true),
            'feedback' => $feedback,
            'answer' => $this->normalizeQuestionAnswer($operation, $question, $rows, $visibility, $showQuestionCorrection),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeParentMediaQuestion(CQuizQuestion $question): ?array
    {
        $parentId = (int) ($question->getParentMediaId() ?? 0);
        if ($parentId <= 0) {
            return null;
        }

        $parent = $this->entityManager->getRepository(CQuizQuestion::class)->find($parentId);
        if (!$parent instanceof CQuizQuestion || 15 !== (int) $parent->getType()) {
            return null;
        }

        return [
            'id' => (int) $parent->getIid(),
            'title' => $parent->getQuestion(),
            'description' => (string) $parent->getDescription(),
            'type' => 15,
            'typeLabel' => $this->getQuestionTypeLabel(15),
            'content' => [
                'title' => $parent->getQuestion(),
                'description' => (string) $parent->getDescription(),
            ],
        ];
    }

    private function getQuestionMaxScore(CQuizQuestion $question): float
    {
        if ($this->isStructuralContentQuestion($question)) {
            return 0.0;
        }

        if (\in_array((int) $question->getType(), [9, 12], true)) {
            $answer = $this->getFirstAnswer($question);
            if ($answer instanceof CQuizAnswer && 0.0 !== $answer->getPonderation()) {
                return (float) $answer->getPonderation();
            }
        }

        return (float) $question->getPonderation();
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     */
    private function getQuestionScore(array $rows): float
    {
        $row = $rows[0] ?? null;

        return $row instanceof TrackEAttempt ? (float) $row->getMarks() : 0.0;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     */
    private function shouldShowQuestionCorrection(array $rows, array $visibility, bool $isCorrect): bool
    {
        if (true !== ($visibility['showCorrections'] ?? false)) {
            return false;
        }

        if (true === ($visibility['showOnlyIncorrect'] ?? false) && $isCorrect) {
            return false;
        }

        return [] !== $rows;
    }

    /**
     * @param array<string, mixed> $visibility
     */
    private function getQuestionFeedback(
        CQuizQuestion $question,
        array $visibility,
        bool $showQuestionCorrection,
        bool $isCorrect,
    ): ?string {
        if (
            $isCorrect
            || !$showQuestionCorrection
            || true !== ($visibility['showFeedback'] ?? false)
            || !$this->isSettingEnabled('exercise.allow_quiz_question_feedback')
        ) {
            return null;
        }

        return '' !== (string) $question->getFeedback() ? (string) $question->getFeedback() : null;
    }

    private function shouldHideManualCorrectionFeedback(bool $requiresManualCorrection, bool $pendingCorrection, float $questionScore): bool
    {
        if (!$requiresManualCorrection || $pendingCorrection) {
            return false;
        }

        return $questionScore > 0.0;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeQuestionAnswer(Operation $operation, CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $type = (int) $question->getType();
        if (\in_array($type, [1, 2, 9, 10, 11, 12, 14, 17, 21, 22], true)) {
            return $this->normalizeChoiceAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (\in_array($type, [3, 27], true)) {
            return $this->normalizeFillBlankAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (\in_array($type, [4, 19, 24, 25], true)) {
            return $this->normalizeMatchingAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (self::DRAGGABLE === $type) {
            return $this->normalizeDraggableAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (\in_array($type, [28, 29], true)) {
            return $this->normalizeDropdownAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (16 === $type) {
            return $this->normalizeCalculatedAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (\in_array($type, [6, self::HOTSPOT_DELINEATION, 26], true)) {
            return $this->normalizeHotspotAnswer($question, $rows, $visibility, $showQuestionCorrection);
        }

        if (5 === $type) {
            return $this->normalizeFreeAnswer($rows, $visibility);
        }

        if (13 === $type) {
            return $this->normalizeOralExpressionAnswer($rows, $visibility);
        }

        if (23 === $type) {
            return $this->normalizeUploadAnswer($rows, $visibility);
        }

        if (self::ANSWER_IN_OFFICE_DOC === $type) {
            return $this->normalizeOnlyofficeAnswer($operation, $rows, $visibility);
        }

        if (self::ANNOTATION === $type) {
            return $this->normalizeAnnotationAnswer($question, $rows, $visibility);
        }

        if (\in_array($type, [15, 31], true)) {
            return $this->normalizeContentAnswer($question);
        }

        return [
            'kind' => 'unsupported',
            'studentAnswer' => $this->normalizeRawRows($rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeContentAnswer(CQuizQuestion $question): array
    {
        return [
            'kind' => 'content',
            'title' => $question->getQuestion(),
            'description' => (string) $question->getDescription(),
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeChoiceAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $selectedIds = array_flip($this->getSavedAnswerIds($rows));
        $trueFalseChoices = $this->getSavedTrueFalseChoices($rows);
        $isTrueFalse = \in_array((int) $question->getType(), [11, 12, 22], true);
        $isDegreeCertainty = 22 === (int) $question->getType();
        $degreeCertaintyChoices = $isDegreeCertainty ? $this->getSavedTrueFalseDegreeCertaintyChoices($rows) : [];
        $options = $this->getQuestionOptions($question);
        $choices = [];
        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showOnlyCorrectAnswers = true === ($visibility['showOnlyCorrectAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);

        foreach ($this->getOrderedAnswers($question) as $answer) {
            $answerId = (int) $answer->getIid();
            $isCorrectAnswer = 1 === (int) $answer->getCorrect();
            if ($showOnlyCorrectAnswers && !$isTrueFalse && !$isCorrectAnswer) {
                continue;
            }

            $isSelected = isset($selectedIds[$answerId]);
            $choice = [
                'id' => $answerId,
                'answer' => $answer->getAnswer(),
                'selected' => $showStudentAnswers && $isSelected,
            ];

            if ($isTrueFalse) {
                if ($isDegreeCertainty) {
                    $selectedOption = (int) ($degreeCertaintyChoices[$answerId]['choice'] ?? 0);
                    $selectedDegree = (int) ($degreeCertaintyChoices[$answerId]['degree'] ?? 0);
                    $choice['selectedDegreeId'] = $showStudentAnswers && $selectedDegree > 0 ? $selectedDegree : null;
                    $choice['selectedDegreeLabel'] = $showStudentAnswers ? $this->getOptionTitle($options, $selectedDegree) : '';
                } else {
                    $selectedOption = $trueFalseChoices[$answerId] ?? 0;
                }

                $choice['selectedOptionId'] = $showStudentAnswers && $selectedOption > 0 ? $selectedOption : null;
                $choice['selectedOptionLabel'] = $showStudentAnswers ? $this->getOptionTitle($options, $selectedOption) : '';
            }

            if ($showExpectedAnswers) {
                if ($isTrueFalse) {
                    $choice['correctOptionId'] = (int) $answer->getCorrect();
                    $choice['correctOptionLabel'] = $this->getOptionTitle($options, (int) $answer->getCorrect());
                } else {
                    $choice['correct'] = $isCorrectAnswer;
                }
            }

            if ($showFeedback && '' !== (string) $answer->getComment()) {
                if ($showExpectedAnswers || $isSelected || ($showOnlyCorrectAnswers && $isCorrectAnswer)) {
                    $choice['comment'] = (string) $answer->getComment();
                }
            }

            $choices[] = $choice;
        }

        return [
            'kind' => $isTrueFalse ? 'true_false' : 'choice',
            'choices' => $choices,
            'options' => array_values($options),
            'hasDegreeCertainty' => $isDegreeCertainty,
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<int, array{choice: int, degree: int}>
     */
    private function getSavedTrueFalseDegreeCertaintyChoices(array $rows): array
    {
        $choices = [];
        foreach ($rows as $row) {
            $parts = explode(':', (string) $row->getAnswer());
            $answerId = isset($parts[0]) ? (int) $parts[0] : 0;
            $optionId = isset($parts[1]) ? (int) $parts[1] : 0;
            $degreeId = isset($parts[2]) ? (int) $parts[2] : 0;
            if ($answerId > 0 && $optionId > 0) {
                $choices[$answerId] = [
                    'choice' => $optionId,
                    'degree' => $degreeId,
                ];
            }
        }

        return $choices;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<string, mixed>
     */
    private function normalizeFillBlankAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $row = $rows[0] ?? null;
        $answer = $this->getFirstAnswer($question);
        $teacherInfo = $answer instanceof CQuizAnswer ? $this->parseFillBlankAnswer($answer->getAnswer(), false) : null;
        $studentInfo = $row instanceof TrackEAttempt ? $this->parseFillBlankAnswer($row->getAnswer(), true) : null;
        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);
        $blankCount = null !== $teacherInfo ? \count($teacherInfo['words']) : \count($studentInfo['student_answer'] ?? []);
        $blanks = [];

        for ($index = 0; $index < $blankCount; ++$index) {
            $blank = [
                'position' => $index + 1,
                'studentAnswer' => $showStudentAnswers
                    ? $this->trimFillBlankOption((string) ($studentInfo['student_answer'][$index] ?? ''))
                    : '',
                'studentScore' => $showStudentAnswers ? (string) ($studentInfo['student_score'][$index] ?? '') : '',
            ];

            if ($showExpectedAnswers && null !== $teacherInfo) {
                $blank['correctAnswer'] = $this->resolveFillBlankCorrectAnswerDisplay((string) ($teacherInfo['words'][$index] ?? ''));
            }

            $blanks[] = $blank;
        }

        return [
            'kind' => 'fill_blanks',
            // The original template contains the correct words in brackets. The result
            // UI uses the structured blanks, so do not return that template when hidden.
            'text' => $showExpectedAnswers ? (string) ($teacherInfo['text'] ?? '') : '',
            'blanks' => $blanks,
            'comment' => $showFeedback && $answer instanceof CQuizAnswer ? (string) $answer->getComment() : '',
            'showStudentAnswers' => $showStudentAnswers,
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeMatchingAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $selected = $this->getSavedMatchingChoices($rows);
        $options = [];
        $prompts = [];
        $answers = $this->getOrderedAnswers($question);
        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);

        foreach ($answers as $answer) {
            $answerId = (int) $answer->getIid();
            if ((int) ($answer->getCorrect() ?? 0) > 0) {
                continue;
            }

            $options[$answerId] = [
                'id' => $answerId,
                'answer' => $answer->getAnswer(),
                'position' => (int) $answer->getPosition(),
            ];
        }

        if ($showExpectedAnswers && SelectWordsQuestion::isMarked($question)) {
            $neutralId = 0;
            foreach ($options as $option) {
                if (1 === $option['position']) {
                    $neutralId = $option['id'];

                    break;
                }
            }
            if ($neutralId > 0) {
                foreach ($answers as $answer) {
                    if ((int) $answer->getCorrect() > 0 && !isset($selected[(int) $answer->getIid()])) {
                        $selected[(int) $answer->getIid()] = $neutralId;
                    }
                }
            }
        }

        foreach ($answers as $answer) {
            $answerId = (int) $answer->getIid();
            $correct = (int) ($answer->getCorrect() ?? 0);
            if ($correct <= 0) {
                continue;
            }

            $hasStudentAnswer = isset($selected[$answerId]);
            $prompt = [
                'id' => $answerId,
                'answer' => $answer->getAnswer(),
                'selectedOptionId' => $showStudentAnswers ? ($selected[$answerId] ?? null) : null,
                'selectedOptionAnswer' => $showStudentAnswers && $hasStudentAnswer ? (string) ($options[$selected[$answerId]]['answer'] ?? '') : '',
                // Sent even when the expected answers are hidden, so the match can be marked right or wrong without revealing it
                'isCorrect' => $showStudentAnswers && $hasStudentAnswer && $selected[$answerId] === $correct,
            ];

            if ($showExpectedAnswers) {
                $prompt['correctOptionId'] = $correct;
                $prompt['correctOptionAnswer'] = (string) ($options[$correct]['answer'] ?? '');
            }

            if ($showFeedback && '' !== (string) $answer->getComment()) {
                if ($showExpectedAnswers || $hasStudentAnswer) {
                    $prompt['comment'] = (string) $answer->getComment();
                }
            }

            $prompts[] = $prompt;
        }

        return [
            'kind' => 'matching',
            'prompts' => $prompts,
            'options' => array_values($options),
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<string, mixed>
     */
    private function normalizeDraggableAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $savedPositions = $this->getSavedMatchingChoices($rows);
        $studentItems = [];
        $expectedItems = [];
        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);

        $answers = $this->getOrderedAnswers($question);
        $targetPositions = ExerciseDraggableAnswerHelper::getTargetPositions($answers);
        foreach ($answers as $answer) {
            $answerId = (int) $answer->getIid();
            $targetPosition = $targetPositions[$answerId] ?? 0;
            if ($targetPosition <= 0) {
                continue;
            }

            $selectedPosition = $savedPositions[$answerId] ?? null;
            $item = [
                'id' => $answerId,
                'answer' => $answer->getAnswer(),
                'selectedPosition' => $selectedPosition,
                'correctPosition' => $showQuestionCorrection ? $targetPosition : null,
                'isCorrect' => null !== $selectedPosition && $selectedPosition === $targetPosition,
                'comment' => $showFeedback && ($showExpectedAnswers || null !== $selectedPosition)
                    ? (string) $answer->getComment()
                    : '',
            ];

            if ($showStudentAnswers && null !== $selectedPosition) {
                $studentItems[] = $item;
            }

            if ($showExpectedAnswers) {
                $expectedItems[] = $item;
            }
        }

        usort($studentItems, static fn (array $left, array $right): int => ((int) ($left['selectedPosition'] ?? 0)) <=> ((int) ($right['selectedPosition'] ?? 0)));
        usort($expectedItems, static fn (array $left, array $right): int => ((int) ($left['correctPosition'] ?? 0)) <=> ((int) ($right['correctPosition'] ?? 0)));

        return [
            'kind' => 'draggable',
            'orientation' => \in_array((string) $question->getExtra(), ['h', 'v'], true) ? (string) $question->getExtra() : 'h',
            'studentItems' => $studentItems,
            'expectedItems' => $showExpectedAnswers ? $expectedItems : [],
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeDropdownAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $selectedAnswerIds = $this->getSavedAnswerIds($rows);
        $selectedIds = array_flip($selectedAnswerIds);
        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showOnlyCorrectAnswers = true === ($visibility['showOnlyCorrectAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);
        $options = [];
        foreach ($this->getOrderedAnswers($question) as $answer) {
            $answerId = (int) $answer->getIid();
            $isCorrectAnswer = 1 === (int) $answer->getCorrect();
            if ($showOnlyCorrectAnswers && !$isCorrectAnswer) {
                continue;
            }

            $isSelected = isset($selectedIds[$answerId]);
            $option = [
                'id' => $answerId,
                'answer' => $answer->getAnswer(),
                'selected' => $showStudentAnswers && $isSelected,
            ];

            if ($showExpectedAnswers) {
                $option['correct'] = $isCorrectAnswer;
            }

            if ($showFeedback && '' !== (string) $answer->getComment()) {
                if ($showExpectedAnswers || $isSelected || ($showOnlyCorrectAnswers && $isCorrectAnswer)) {
                    $option['comment'] = (string) $answer->getComment();
                }
            }

            $options[] = $option;
        }

        return [
            'kind' => 'dropdown',
            'selectedId' => $showStudentAnswers && [] !== $selectedAnswerIds ? $selectedAnswerIds[0] : null,
            'options' => $options,
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<string, mixed>
     */
    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<string, mixed>
     */
    private function normalizeCalculatedAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $row = $rows[0] ?? null;
        $studentValues = [];
        $exeId = 0;
        if ($row instanceof TrackEAttempt) {
            $studentValues = $this->parseCalculatedStudentAnswer((string) $row->getAnswer());
            $exeId = $row->getTrackEExercise()->getExeId();
        }

        $answer = $this->getFirstAnswer($question);
        $parsed = $answer instanceof CQuizAnswer
            ? $this->parseCalculatedAnswer((string) $answer->getAnswer())
            : ['text' => '', 'variables' => [], 'formulas' => []];

        $questionIid = (int) ($question->getIid() ?? 0);
        $text = $parsed['text'];
        $variableValues = [];
        foreach ($parsed['variables'] as $name => $variable) {
            $value = $this->generateCalculatedVariableValue(
                (string) $variable['intervals'],
                (int) $variable['decimals'],
                $exeId,
                $questionIid,
                $name
            );
            $variableValues[$name] = $value;
            $text = str_replace('[#'.$name.']', $this->formatCalculatedValue($value, (int) $variable['decimals']), $text);
        }

        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);

        $formulas = [];
        foreach ($parsed['formulas'] as $formula) {
            [$expected, $min, $max] = $this->evaluateCalculatedFormula(
                (string) $formula['formula'],
                $variableValues,
                (float) $formula['tolerance'],
                (string) $formula['toleranceType'],
                (int) $formula['decimals']
            );
            // A formula may use the result of a previous one (e.g. [=total] = result + c), as in the legacy tool.
            $variableValues[$formula['name']] = $expected;
            $studentValue = (string) ($studentValues[$formula['name']] ?? '');
            $correct = '' !== $studentValue && is_numeric($studentValue) && (float) $studentValue >= $min && (float) $studentValue <= $max;

            $formulas[] = [
                'name' => $formula['name'],
                'studentAnswer' => $showStudentAnswers ? $studentValue : '',
                'expectedAnswer' => $showExpectedAnswers ? $this->formatCalculatedValue($expected, (int) $formula['decimals']) : null,
                'expectedRange' => $showExpectedAnswers && (float) $formula['tolerance'] > 0
                    ? [
                        $this->formatCalculatedValue($min, (int) $formula['decimals']),
                        $this->formatCalculatedValue($max, (int) $formula['decimals']),
                    ]
                    : null,
                'correct' => $showExpectedAnswers ? $correct : null,
                'score' => $formula['score'],
            ];
        }

        return [
            'kind' => 'calculated',
            'text' => $text,
            'formulas' => $formulas,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function parseCalculatedStudentAnswer(string $value): array
    {
        $values = [];
        foreach (explode(';', trim($value, ';')) as $pair) {
            if ('' === $pair) {
                continue;
            }

            $parts = explode(':', $pair, 2);
            if (2 !== \count($parts)) {
                continue;
            }

            $values[trim($parts[0])] = trim($parts[1]);
        }

        return $values;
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
     * Deterministic reimplementation matching ExerciseRuntimeProvider::generateCalculatedVariableValue()
     * so the correction shows the exact same generated values the student saw while answering.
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
     * @param array<string, float> $variableValues
     *
     * @return array{0: float, 1: float, 2: float} [result, min, max]
     */
    private function evaluateCalculatedFormula(string $formula, array $variableValues, float $tolerance, string $toleranceType, int $decimals): array
    {
        $expression = ' '.$formula.' ';
        foreach ($variableValues as $name => $value) {
            $expression = (string) preg_replace(
                '/\b'.preg_quote($name, '/').'\b/',
                ' '.$this->formatCalculatedValue($value, 10).' ',
                $expression
            );
        }

        // EvalMath's log() maps straight to PHP's log() (natural log), not base 10 — match the
        // legacy exercise tool (public/main/exercise/calculated_answer.class.php) by rewriting
        // log(x) to the base-10 ratio before evaluating.
        $expression = (string) preg_replace('/log\(([^)]+)\)/', '(ln($1)/ln(10))', $expression);

        $math = new EvalMath();
        $result = $math->evaluate($expression);
        $result = false === $result ? 0.0 : (float) $result;

        $min = $result;
        $max = $result;
        if ($tolerance > 0) {
            $delta = 'percent' === $toleranceType ? abs($result) * $tolerance / 100 : $tolerance;
            $min = $result - $delta;
            $max = $result + $delta;
        }

        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }

        return [round($result, $decimals), round($min, $decimals), round($max, $decimals)];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<string, mixed>
     */
    private function normalizeHotspotAnswer(CQuizQuestion $question, array $rows, array $visibility, bool $showQuestionCorrection): array
    {
        $row = $rows[0] ?? null;
        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $showExpectedAnswers = $showQuestionCorrection && true === ($visibility['showExpectedAnswers'] ?? false);
        $showFeedback = true === ($visibility['showFeedback'] ?? false);
        $studentPoints = $showStudentAnswers && $row instanceof TrackEAttempt ? $this->parseHotspotCoordinates((string) $row->getAnswer()) : [];
        $zones = [];
        $isDelineation = self::HOTSPOT_DELINEATION === (int) $question->getType();
        $allowedHotspotTypes = $isDelineation ? ['delineation', 'oar'] : ['square', 'circle', 'poly'];

        if ($showExpectedAnswers) {
            foreach ($this->getOrderedAnswers($question) as $answer) {
                $hotspotType = (string) ($answer->getHotspotType() ?: ($isDelineation ? 'delineation' : 'square'));
                if (!\in_array($hotspotType, $allowedHotspotTypes, true)) {
                    continue;
                }

                $coordinates = (string) ($answer->getHotspotCoordinates() ?: '');
                $zones[] = [
                    'id' => (int) $answer->getIid(),
                    'answer' => $answer->getAnswer(),
                    'comment' => $showFeedback ? (string) $answer->getComment() : '',
                    'score' => (float) $answer->getPonderation(),
                    'position' => (int) $answer->getPosition(),
                    'hotspotType' => $hotspotType,
                    'coordinates' => $coordinates,
                    'points' => $this->parseHotspotCoordinates($coordinates),
                ];
            }
        }

        return [
            'kind' => 'hotspot',
            'imageUrl' => $this->getHotspotImageUrl($question),
            'imageName' => $this->getHotspotImageName($question),
            'studentPoints' => $studentPoints,
            'zones' => $zones,
            'combination' => 26 === (int) $question->getType(),
            'delineation' => $isDelineation,
        ];
    }

    /**
     * @return array<int, array{x: float, y: float, label: int, answerId?: int}>
     */
    private function parseHotspotCoordinates(string $value): array
    {
        $points = [];
        foreach (explode('|', $value) as $index => $coordinate) {
            $answerId = 0;
            $coordinateValue = trim($coordinate);
            if (str_contains($coordinateValue, ':')) {
                [$answerIdValue, $coordinateValue] = explode(':', $coordinateValue, 2);
                $answerId = (int) $answerIdValue;
            }

            $parts = array_map('trim', explode(';', $coordinateValue));
            if (\count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
                continue;
            }

            $point = [
                'x' => (float) $parts[0],
                'y' => (float) $parts[1],
                'label' => $index + 1,
            ];
            if ($answerId > 0) {
                $point['answerId'] = $answerId;
            }

            $points[] = $point;
        }

        return $points;
    }

    private function getHotspotImageUrl(CQuizQuestion $question): string
    {
        try {
            return $this->resourceNodeRepository->getResourceFileUrl($question->getResourceNode());
        } catch (Throwable) {
            return '';
        }
    }

    private function getHotspotImageName(CQuizQuestion $question): string
    {
        $resourceNode = $question->getResourceNode();
        if (!$resourceNode instanceof ResourceNode) {
            return '';
        }

        $resourceFile = $resourceNode->getResourceFiles()->first();

        return $resourceFile instanceof ResourceFile ? (string) $resourceFile->getOriginalName() : (string) $resourceNode->getTitle();
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeFreeAnswer(array $rows, array $visibility): array
    {
        $row = $rows[0] ?? null;
        if (!$row instanceof TrackEAttempt) {
            return [
                'kind' => 'free_answer',
                'studentAnswer' => '',
                'teacherComment' => null,
                'marks' => 0.0,
            ];
        }

        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);

        return [
            'kind' => 'free_answer',
            'studentAnswer' => $showStudentAnswers ? $row->getAnswer() : '',
            'teacherComment' => true === ($visibility['showFeedback'] ?? false) && '' !== $row->getTeacherComment() ? $row->getTeacherComment() : null,
            'teacherAudioUrl' => $this->getTeacherAudioUrl($row, $visibility),
            'marks' => (float) $row->getMarks(),
            'showStudentAnswers' => $showStudentAnswers,
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeAnnotationAnswer(CQuizQuestion $question, array $rows, array $visibility): array
    {
        $row = $rows[0] ?? null;

        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);
        $annotationAnswer = $showStudentAnswers && $row instanceof TrackEAttempt
            ? $this->parseAnnotationAnswer((string) $row->getAnswer())
            : ['paths' => [], 'texts' => []];

        return [
            'kind' => 'annotation',
            'imageUrl' => $this->getHotspotImageUrl($question),
            'imageName' => $this->getHotspotImageName($question),
            'paths' => $annotationAnswer['paths'],
            'texts' => $annotationAnswer['texts'],
            'teacherComment' => $row instanceof TrackEAttempt && true === ($visibility['showFeedback'] ?? false) && '' !== $row->getTeacherComment() ? $row->getTeacherComment() : null,
            'teacherAudioUrl' => $row instanceof TrackEAttempt ? $this->getTeacherAudioUrl($row, $visibility) : null,
            'marks' => $row instanceof TrackEAttempt ? (float) $row->getMarks() : 0.0,
            'showStudentAnswers' => $showStudentAnswers,
        ];
    }

    /**
     * @return array{paths: array<int, array{points: array<int, array{x: float, y: float}>}>, texts: array<int, array{text: string, x: float, y: float}>}
     */
    private function parseAnnotationAnswer(string $value): array
    {
        $result = [
            'paths' => [],
            'texts' => [],
        ];

        foreach (explode('|', $value) as $item) {
            $item = trim($item);
            if ('' === $item) {
                continue;
            }

            $parts = explode(')(', $item);
            $type = array_shift($parts);
            if ('P' === $type) {
                $points = [];
                foreach ($parts as $point) {
                    $decoded = $this->decodeAnnotationPoint($point);
                    if (null !== $decoded) {
                        $points[] = $decoded;
                    }
                }

                if (\count($points) >= 2) {
                    $result['paths'][] = ['points' => $points];
                }

                continue;
            }

            if ('T' === $type && \count($parts) >= 2) {
                $text = trim((string) array_shift($parts));
                $decoded = $this->decodeAnnotationPoint((string) ($parts[0] ?? ''));
                if ('' !== $text && null !== $decoded) {
                    $result['texts'][] = [
                        'text' => $text,
                        'x' => $decoded['x'],
                        'y' => $decoded['y'],
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * @return array{x: float, y: float}|null
     */
    private function decodeAnnotationPoint(string $value): ?array
    {
        $parts = array_map('trim', explode(';', $value));
        if (\count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return null;
        }

        return [
            'x' => (float) $parts[0],
            'y' => (float) $parts[1],
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeUploadAnswer(array $rows, array $visibility): array
    {
        $row = $rows[0] ?? null;
        if (!$row instanceof TrackEAttempt) {
            return [
                'kind' => 'upload_answer',
                'files' => [],
                'teacherComment' => null,
                'marks' => 0.0,
            ];
        }

        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);

        return [
            'kind' => 'upload_answer',
            'files' => $showStudentAnswers ? $this->normalizeAttemptFiles($row) : [],
            'teacherComment' => true === ($visibility['showFeedback'] ?? false) && '' !== $row->getTeacherComment() ? $row->getTeacherComment() : null,
            'teacherAudioUrl' => $this->getTeacherAudioUrl($row, $visibility),
            'marks' => (float) $row->getMarks(),
            'showStudentAnswers' => $showStudentAnswers,
        ];
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeOnlyofficeAnswer(Operation $operation, array $rows, array $visibility): array
    {
        $row = $rows[0] ?? null;
        if (!$row instanceof TrackEAttempt) {
            return [
                'kind' => 'onlyoffice',
                'files' => [],
                'teacherComment' => null,
                'marks' => 0.0,
            ];
        }

        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);

        return [
            'kind' => 'onlyoffice',
            'files' => $showStudentAnswers ? $this->normalizeAttemptFiles($row) : [],
            'editorUrl' => $showStudentAnswers ? $this->getOnlyofficeReviewEditorUrl($operation, $row) : '',
            'teacherComment' => true === ($visibility['showFeedback'] ?? false) && '' !== $row->getTeacherComment() ? $row->getTeacherComment() : null,
            'teacherAudioUrl' => $this->getTeacherAudioUrl($row, $visibility),
            'marks' => (float) $row->getMarks(),
            'showStudentAnswers' => $showStudentAnswers,
        ];
    }

    private function getOnlyofficeReviewEditorUrl(Operation $operation, TrackEAttempt $row): string
    {
        $attempt = $row->getTrackEExercise();
        $quiz = $attempt->getQuiz();
        $course = $attempt->getCourse();
        if (null === $quiz || null === $quiz->getIid() || null === $course || null === $course->getId()) {
            return '';
        }

        $resourceNode = null;
        foreach ($row->getAttemptFiles() as $attemptFile) {
            if (!$attemptFile instanceof AttemptFile) {
                continue;
            }

            $candidate = $attemptFile->getResourceNode();
            if ($candidate instanceof ResourceNode) {
                $resourceNode = $candidate;

                break;
            }
        }

        if (!$resourceNode instanceof ResourceNode || null === $resourceNode->getId()) {
            return '';
        }

        $request = $this->requestStack->getCurrentRequest();
        $query = [
            'resourceNodeId' => (int) $resourceNode->getId(),
            'exerciseId' => (int) $quiz->getIid(),
            'exeId' => (int) $attempt->getExeId(),
            'questionId' => (int) $row->getQuestionId(),
            'cid' => (int) $course->getId(),
            'sid' => (int) ($attempt->getSession()?->getId() ?? 0),
            'gid' => (int) $this->cidReqHelper->getGroupId(),
            'origin' => 'exercise',
            'embedded' => 1,
            'readOnly' => 1,
        ];

        return '/plugin/Onlyoffice/editor.php?'.http_build_query($query);
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     * @param array<string, mixed>      $visibility
     *
     * @return array<string, mixed>
     */
    private function normalizeOralExpressionAnswer(array $rows, array $visibility): array
    {
        $row = $rows[0] ?? null;
        if (!$row instanceof TrackEAttempt) {
            return [
                'kind' => 'oral_expression',
                'files' => [],
                'text' => '',
                'teacherComment' => null,
                'marks' => 0.0,
            ];
        }

        $showStudentAnswers = true === ($visibility['showStudentAnswers'] ?? true);

        return [
            'kind' => 'oral_expression',
            'files' => $showStudentAnswers ? $this->normalizeAttemptFiles($row, true) : [],
            // The written text sent with the audio, shown as HTML; the legacy page saved it unfiltered
            'text' => $showStudentAnswers && '' !== $row->getAnswer() ? (string) LegacySecurity::remove_XSS($row->getAnswer(), STUDENT) : '',
            'teacherComment' => true === ($visibility['showFeedback'] ?? false) && '' !== $row->getTeacherComment() ? $row->getTeacherComment() : null,
            'teacherAudioUrl' => $this->getTeacherAudioUrl($row, $visibility),
            'marks' => (float) $row->getMarks(),
            'showStudentAnswers' => $showStudentAnswers,
        ];
    }

    /**
     * @return array<int, array{id: int, name: string, size: int, mimeType: string, url: string, inlineUrl: string}>
     */
    private function normalizeAttemptFiles(TrackEAttempt $row, bool $withInlineUrl = false): array
    {
        $files = [];
        foreach ($row->getAttemptFiles() as $attemptFile) {
            if (!$attemptFile instanceof AttemptFile) {
                continue;
            }

            $resourceNode = $attemptFile->getResourceNode();
            if (!$resourceNode instanceof ResourceNode) {
                continue;
            }

            $resourceFile = $resourceNode->getResourceFiles()->first();
            $url = $this->getAttemptFileDownloadUrl($row, $resourceNode);

            $files[] = [
                'id' => (int) $resourceNode->getId(),
                'name' => (string) ($resourceFile instanceof ResourceFile ? $resourceFile->getOriginalName() : $resourceNode->getTitle()),
                'size' => (int) ($resourceFile instanceof ResourceFile ? $resourceFile->getSize() : 0),
                'mimeType' => (string) ($resourceFile instanceof ResourceFile ? $resourceFile->getMimeType() : ''),
                'url' => $url,
                'inlineUrl' => $withInlineUrl ? $this->getAttemptFileDownloadUrl($row, $resourceNode, true) : $url,
            ];
        }

        return $files;
    }

    /**
     * The teacher's recorded comment on the question (formerly ExerciseLib::getOralFeedbackAudio()), shown
     * wherever the written comment is.
     *
     * @param array<string, mixed> $visibility
     */
    private function getTeacherAudioUrl(TrackEAttempt $row, array $visibility): ?string
    {
        if (true !== ($visibility['showFeedback'] ?? false)) {
            return null;
        }

        $url = null;
        foreach ($row->getAttemptFeedbacks() as $feedback) {
            $resourceNode = $feedback->getResourceNode();
            if ($resourceNode instanceof ResourceNode) {
                $url = $this->getAttemptFileDownloadUrl($row, $resourceNode, true);
            }
        }

        return '' !== $url ? $url : null;
    }

    private function getAttemptFileDownloadUrl(TrackEAttempt $attemptRow, ResourceNode $resourceNode, bool $inline = false): string
    {
        $attempt = $attemptRow->getTrackEExercise();
        $quiz = $attempt->getQuiz();
        if (null === $quiz || null === $quiz->getIid() || null === $resourceNode->getId()) {
            return '';
        }

        $query = [
            'cid' => (int) $attempt->getCourse()->getId(),
        ];

        $session = $attempt->getSession();
        if (null !== $session) {
            $query['sid'] = (int) $session->getId();
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null !== $request) {
            if ($inline) {
                $query['inline'] = 1;
            }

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

    /**
     * @return array<int, CQuizAnswer>
     */
    private function getOrderedAnswers(CQuizQuestion $question): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('answer')
            ->from(CQuizAnswer::class, 'answer')
            ->andWhere('IDENTITY(answer.question) = :questionId')
            ->setParameter('questionId', (int) $question->getIid(), Types::INTEGER)
            ->orderBy('answer.position', 'ASC')
            ->addOrderBy('answer.iid', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return array_values(array_filter($rows, static fn (mixed $answer): bool => $answer instanceof CQuizAnswer));
    }

    private function getFirstAnswer(CQuizQuestion $question): ?CQuizAnswer
    {
        $answers = $this->getOrderedAnswers($question);

        return $answers[0] ?? null;
    }

    /**
     * @return array<int, array{id: int, title: string, position: int}>
     */
    private function getQuestionOptions(CQuizQuestion $question): array
    {
        $options = [];
        foreach ($question->getOptions() as $option) {
            if (!$option instanceof CQuizQuestionOption || null === $option->getIid()) {
                continue;
            }

            $options[(int) $option->getIid()] = [
                'id' => (int) $option->getIid(),
                'title' => (string) $option->getTitle(),
                'position' => (int) $option->getPosition(),
            ];
        }

        uasort($options, static fn (array $a, array $b): int => ((int) $a['position']) <=> ((int) $b['position']));

        return $options;
    }

    /**
     * @param array<int, array{id: int, title: string, position: int}> $options
     */
    private function getOptionTitle(array $options, int $optionId): string
    {
        if (isset($options[$optionId])) {
            return (string) ($options[$optionId]['title'] ?? '');
        }

        foreach ($options as $option) {
            if ((int) ($option['position'] ?? 0) === $optionId) {
                return (string) ($option['title'] ?? '');
            }
        }

        return '';
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<int, int>
     */
    private function getSavedAnswerIds(array $rows): array
    {
        $answerIds = [];
        foreach ($rows as $row) {
            $answerId = (int) $row->getAnswer();
            if ($answerId > 0 && !\in_array($answerId, $answerIds, true)) {
                $answerIds[] = $answerId;
            }
        }

        return $answerIds;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<int, int>
     */
    private function getSavedTrueFalseChoices(array $rows): array
    {
        $choices = [];
        foreach ($rows as $row) {
            $parts = explode(':', (string) $row->getAnswer());
            $answerId = isset($parts[0]) ? (int) $parts[0] : 0;
            $optionId = isset($parts[1]) ? (int) $parts[1] : 0;
            if ($answerId > 0 && $optionId > 0) {
                $choices[$answerId] = $optionId;
            }
        }

        return $choices;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<int, int>
     */
    private function getSavedMatchingChoices(array $rows): array
    {
        $choices = [];
        foreach ($rows as $row) {
            $position = $row->getPosition();
            if (null === $position || $position <= 0) {
                continue;
            }

            $choices[(int) $position] = (int) $row->getAnswer();
        }

        return $choices;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     *
     * @return array<int, array{answer: string, position: int|null, marks: float}>
     */
    private function normalizeRawRows(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'answer' => $row->getAnswer(),
                'position' => $row->getPosition(),
                'marks' => (float) $row->getMarks(),
            ];
        }

        return $result;
    }

    /**
     * @return array{
     *     text: string,
     *     system_string: string,
     *     words: array<int, string>,
     *     words_with_bracket: array<int, string>,
     *     common_words: array<int, string>,
     *     student_answer: array<int, string>,
     *     student_score: array<int, string>,
     *     blank_separator_start: string,
     *     blank_separator_end: string
     * }
     */
    private function parseFillBlankAnswer(string $answer, bool $isStudentAnswer): array
    {
        $parts = [];
        if (1 === preg_match('/(.*)::(.*)$/s', $answer, $matches)) {
            $parts = [(string) ($matches[1] ?? ''), (string) ($matches[2] ?? '')];
        } else {
            $parts = [$answer, ''];
        }

        $systemString = $parts[1];
        $systemParts = explode('@', $systemString, 2);
        $details = explode(':', (string) ($systemParts[0] ?? ''));
        $separatorNumber = \count($details) >= 3 ? (int) ($details[2] ?? 0) : 0;
        [$start, $end] = $this->getFillBlankSeparators($separatorNumber);
        $startPattern = preg_quote($start, '/');
        $endPattern = preg_quote($end, '/');
        $wordMatches = [];
        preg_match_all('/'.$startPattern.'[^'.$endPattern.']*'.$endPattern.'/', $parts[0], $wordMatches);
        $wordsWithBracket = \is_array($wordMatches[0] ?? null) ? $wordMatches[0] : [];
        $words = [];
        foreach ($wordsWithBracket as $word) {
            $words[] = trim((string) $word, $start.$end);
        }

        $commonWordsString = preg_replace('/'.$startPattern.'[^'.$endPattern.']*'.$endPattern.'/', '::', $parts[0]);
        if (!\is_string($commonWordsString)) {
            $commonWordsString = '';
        }

        $studentAnswer = [];
        $studentScore = [];
        if ($isStudentAnswer) {
            $baseWords = [];
            $baseWordsWithBracket = [];
            $count = \count($words);
            for ($index = 0; $index < $count; ++$index) {
                $baseWordsWithBracket[] = $wordsWithBracket[$index] ?? '';
                $baseWords[] = $words[$index] ?? '';
                ++$index;
                $studentAnswer[] = $words[$index] ?? '';
                ++$index;
                $studentScore[] = $words[$index] ?? '0';
            }
            $words = $baseWords;
            $wordsWithBracket = $baseWordsWithBracket;
            $commonWordsString = preg_replace('/::::::/', '::', $commonWordsString) ?: '';
        }

        return [
            'text' => $parts[0],
            'system_string' => $systemString,
            'words' => $words,
            'words_with_bracket' => $wordsWithBracket,
            'common_words' => explode('::', $commonWordsString),
            'student_answer' => $studentAnswer,
            'student_score' => $studentScore,
            'blank_separator_start' => $start,
            'blank_separator_end' => $end,
        ];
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
     * A raw blank word may encode a menu (single "|", first item is the
     * correct answer) or several accepted free-text answers (double "||").
     * Resolve it to the text that should actually be displayed as "the
     * correct answer", instead of the raw pipe-joined string. Mirrors the
     * detection in ExerciseAttemptScoringService::isFillBlankStudentAnswerGood().
     */
    private function resolveFillBlankCorrectAnswerDisplay(string $rawAnswer): string
    {
        if (str_contains($rawAnswer, '|') && !str_contains($rawAnswer, '||')) {
            $menuAnswers = array_map([$this, 'trimFillBlankOption'], explode('|', $rawAnswer));

            return (string) ($menuAnswers[0] ?? '');
        }

        if (str_contains($rawAnswer, '||')) {
            $answers = array_map([$this, 'trimFillBlankOption'], preg_split('/\|\|/', $rawAnswer) ?: []);

            return implode(' / ', $answers);
        }

        return $this->trimFillBlankOption($rawAnswer);
    }

    private function trimFillBlankOption(string $value): string
    {
        // Display only: drops the formatting tags an option can keep from the text it was cut from
        // (e.g. "haben <font size="2">"), after the entities since the learner's answer is saved escaped
        $text = strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
    }

    private function isStructuralContentQuestion(CQuizQuestion $question): bool
    {
        return \in_array((int) $question->getType(), [15, 31], true);
    }

    private function requiresManualCorrection(CQuizQuestion $question): bool
    {
        return \in_array((int) $question->getType(), [5, 13, 20, 23, self::ANSWER_IN_OFFICE_DOC], true);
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
            9 => 'Exact Selection',
            10 => 'Unique answer with unknown',
            11 => 'Multiple answer true/false',
            12 => 'Multiple answer combination true/false',
            14 => 'Global multiple answer',
            17 => 'Unique answer with images',
            18 => 'Sequence ordering',
            19 => 'Matching draggable',
            20 => 'Annotation',
            21 => 'Reading comprehension',
            22 => 'Multiple answer true/false with degree of certainty',
            23 => 'Upload answer',
            24 => 'Matching combination',
            25 => 'Matching draggable combination',
            26 => 'Hotspot combination',
            27 => 'Fill in blanks combination',
            28 => 'Multiple answer dropdown combination',
            29 => 'Multiple answer dropdown',
            self::ANSWER_IN_OFFICE_DOC => 'Answer in Office document',
            31 => 'Page break',
            default => 'Question',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function getFinalActions(CQuiz $quiz, TrackEExercise $attempt, Course $course, ?Session $session, bool $isReviewMode): array
    {
        $currentUser = $this->security->getUser();
        $currentUserId = $currentUser instanceof User ? (int) $currentUser->getId() : 0;
        $attemptUserId = (int) $attempt->getUser()->getId();
        $isLearningPathAttempt = (int) $attempt->getOrigLpId() > 0
            || (int) $attempt->getOrigLpItemId() > 0
            || (int) $attempt->getOrigLpItemViewId() > 0;
        $isOwnAttempt = $currentUserId > 0 && $currentUserId === $attemptUserId;
        $showFinalActions = !$isReviewMode && !$isLearningPathAttempt && $isOwnAttempt;
        // Use the same counter as the start processor for retries inside a lesson.
        $attemptCount = $isLearningPathAttempt
            ? $this->trackEExerciseRepository->countUserAttemptsInContext(
                (int) $quiz->getIid(),
                (int) $course->getId(),
                null !== $session ? (int) $session->getId() : null,
                $attemptUserId,
                [
                    'lpId' => (int) $attempt->getOrigLpId(),
                    'lpItemId' => (int) $attempt->getOrigLpItemId(),
                    'lpItemViewId' => (int) $attempt->getOrigLpItemViewId(),
                ],
            )
            : $this->getAttemptCountForResultContext($quiz, $attempt, $course, $session);
        $maxAttempt = (int) $quiz->getMaxAttempt();
        $attemptLimitReached = $maxAttempt > 0 && $attemptCount >= $maxAttempt;
        $canRetryInLearnpath = $isLearningPathAttempt
            && !$isReviewMode
            && $isOwnAttempt
            && $currentUser instanceof User
            && !$this->isSettingEnabled('exercise.exercises_disable_new_attempts')
            && $this->canRetryInLearnpath($quiz, $attempt, $course, $session, $currentUser);
        $canTryAgain = ($showFinalActions || $canRetryInLearnpath)
            && $this->isExerciseOpenForRetry($quiz)
            && !$attemptLimitReached;

        return [
            'isLearningPathAttempt' => $isLearningPathAttempt,
            'isOwnAttempt' => $isOwnAttempt,
            'showFinalActions' => $showFinalActions,
            'canTryAgain' => $canTryAgain,
            'attemptCount' => $attemptCount,
            'maxAttempt' => $maxAttempt,
            'remainingAttempts' => $maxAttempt > 0 ? max(0, $maxAttempt - $attemptCount) : null,
        ];
    }

    private function canRetryInLearnpath(CQuiz $quiz, TrackEExercise $attempt, Course $course, ?Session $session, User $user): bool
    {
        $lpContext = $this->exerciseLearnpathVisibilityHelper->resolveValidatedAttemptTriple($quiz, $course, $session, $user);
        if ($lpContext['lpId'] <= 0
            || $lpContext['lpId'] !== (int) $attempt->getOrigLpId()
            || $lpContext['lpItemId'] !== (int) $attempt->getOrigLpItemId()
            || $lpContext['lpItemViewId'] !== (int) $attempt->getOrigLpItemViewId()
        ) {
            return false;
        }

        $lp = $this->entityManager->find(CLp::class, $lpContext['lpId']);

        return $lp instanceof CLp && !$lp->getPreventReinit();
    }

    private function getAttemptCountForResultContext(CQuiz $quiz, TrackEExercise $attempt, Course $course, ?Session $session): int
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(resultAttempt.exeId)')
            ->from(TrackEExercise::class, 'resultAttempt')
            ->andWhere('IDENTITY(resultAttempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(resultAttempt.course) = :courseId')
            ->andWhere('IDENTITY(resultAttempt.user) = :userId')
            ->andWhere('(resultAttempt.status = :emptyStatus OR resultAttempt.status = :completedStatus)')
            ->andWhere('resultAttempt.origLpId = :learnpathId')
            ->andWhere('resultAttempt.origLpItemId = :learnpathItemId')
            ->andWhere('resultAttempt.origLpItemViewId = :learnpathItemViewId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $attempt->getUser()->getId(), Types::INTEGER)
            ->setParameter('emptyStatus', self::STATUS_LEGACY_COMPLETED, Types::STRING)
            ->setParameter('completedStatus', self::STATUS_COMPLETED, Types::STRING)
            ->setParameter('learnpathId', (int) $attempt->getOrigLpId(), Types::INTEGER)
            ->setParameter('learnpathItemId', (int) $attempt->getOrigLpItemId(), Types::INTEGER)
            ->setParameter('learnpathItemViewId', (int) $attempt->getOrigLpItemViewId(), Types::INTEGER)
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(resultAttempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('resultAttempt.session IS NULL');
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    private function isExerciseOpenForRetry(CQuiz $quiz): bool
    {
        $now = new DateTimeImmutable();
        $startTime = $quiz->getStartTime();
        if ($startTime instanceof DateTimeInterface && $startTime > $now) {
            return false;
        }

        $endTime = $quiz->getEndTime();
        if ($endTime instanceof DateTimeInterface && $endTime < $now) {
            return false;
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getRanking(CQuiz $quiz, Course $course, ?Session $session, TrackEExercise $currentAttempt): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('attempt')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('IDENTITY(attempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->andWhere('(attempt.status = :legacyCompletedStatus OR attempt.status = :completedStatus)')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('legacyCompletedStatus', self::STATUS_LEGACY_COMPLETED, Types::STRING)
            ->setParameter('completedStatus', self::STATUS_COMPLETED, Types::STRING)
            ->orderBy('attempt.score', 'DESC')
            ->addOrderBy('attempt.exeDate', 'ASC')
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(attempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('attempt.session IS NULL');
        }

        $rows = $queryBuilder->getQuery()->getResult();
        $bestAttemptsByUser = [];
        foreach ($rows as $row) {
            if (!$row instanceof TrackEExercise) {
                continue;
            }

            $userId = (int) $row->getUser()->getId();
            if ($userId <= 0 || isset($bestAttemptsByUser[$userId])) {
                continue;
            }

            $bestAttemptsByUser[$userId] = $row;
        }

        $ranking = [];
        $position = 0;
        $lastScore = null;
        foreach (array_values($bestAttemptsByUser) as $index => $row) {
            $score = (float) $row->getScore();
            if (null === $lastScore || $score < $lastScore) {
                $position = $index + 1;
            }
            $lastScore = $score;

            $ranking[] = [
                'position' => $position,
                'userId' => (int) $row->getUser()->getId(),
                'user' => $this->getUserDisplayName($row->getUser()),
                'score' => $score,
                'maxScore' => (float) $row->getMaxScore(),
                'date' => $row->getExeDate()->format(DateTimeInterface::ATOM),
                'currentUser' => (int) $row->getUser()->getId() === (int) $currentAttempt->getUser()->getId(),
            ];
        }

        return $ranking;
    }

    private function getUserDisplayName(User $user): string
    {
        $username = method_exists($user, 'getUsername') ? trim((string) $user->getUsername()) : '';
        if ('' !== $username) {
            return $username;
        }

        return 'User #'.(int) $user->getId();
    }
}
