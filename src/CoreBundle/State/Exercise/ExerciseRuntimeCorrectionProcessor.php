<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseRuntimeCorrection;
use Chamilo\CoreBundle\Entity\AttemptFeedback;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEAttemptQualify;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookStatisticsHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use DateTime;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use QuestionOptionsEvaluationPlugin;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Corrects manual Vue runtime answers using the migrated tracking flow.
 *
 * @implements ProcessorInterface<ExerciseRuntimeCorrection, ExerciseRuntimeCorrection>
 */
final readonly class ExerciseRuntimeCorrectionProcessor implements ProcessorInterface
{
    private const STATUS_COMPLETED = 'completed';
    private const FREE_ANSWER = 5;
    private const ORAL_EXPRESSION = 13;
    private const UPLOAD_ANSWER = 23;
    private const ANSWER_IN_OFFICE_DOC = 30;
    private const ANNOTATION = 20;
    private const LP_ITEM_TYPE_QUIZ = 'quiz';
    private const LP_ITEM_TYPE_DIR = 'dir';
    private const LP_STATUS_FAILED = 'failed';
    private const LP_STATUS_PASSED = 'passed';
    private const FEEDBACK_TYPE_DIRECT = 1;
    private const AUDIO_OPERATION = 'post_exercise_runtime_correction_audio';
    private const QUESTION_SCORE_OPERATION = 'post_exercise_runtime_question_score';

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private Security $security,
        private GradebookLinkManager $gradebookLinkManager,
        private SettingsManager $settingsManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private AiDisclosureHelper $aiDisclosureHelper,
        private TranslatorInterface $translator,
        private readonly MessageHelper $messageHelper,
        private GradebookStatisticsHelper $gradebookStatisticsHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ExerciseRuntimeCorrection
    {
        if (self::AUDIO_OPERATION === $operation->getName()) {
            return $this->processTeacherAudio($uriVariables);
        }

        if (!$data instanceof ExerciseRuntimeCorrection) {
            throw new BadRequestHttpException('Invalid exercise runtime correction payload.');
        }

        if (self::QUESTION_SCORE_OPERATION === $operation->getName()) {
            return $this->processQuestionScore($data, $uriVariables);
        }

        [$course, $session, $exerciseId, $attemptId, $questionId, $quiz, $attempt, $question] = $this->resolveCorrectionTarget(
            isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : (int) ($data->exerciseId ?? 0),
            isset($uriVariables['attemptId']) ? (int) $uriVariables['attemptId'] : (int) ($data->attemptId ?? 0),
            (int) ($data->questionId ?? 0),
        );

        $maxScore = (float) $question->getPonderation();
        $marks = (float) $data->marks;
        if ($marks < 0.0 || $marks > $maxScore) {
            throw new BadRequestHttpException('The correction score must be between zero and the question maximum score.');
        }

        $rows = $this->getAttemptRows($attemptId, $questionId);
        if ([] === $rows) {
            $rows[] = $this->createEmptyAttemptRow($attempt, $questionId);
        }

        $teacherComment = (string) $data->teacherComment;
        $previousMarks = $this->getCurrentQuestionMarks($rows);
        $correctionChanged = $this->hasCorrectionChanged($rows, $marks, $teacherComment);

        foreach ($rows as $row) {
            $row
                ->setMarks($marks)
                ->setTeacherComment($teacherComment)
                ->setTms(new DateTime())
            ;
        }

        if ($correctionChanged && $this->hasScoreChanged($previousMarks, $marks)) {
            $this->recordQuestionScoreUpdateEvent($attempt, $questionId, $previousMarks, $marks);
        }

        $final = (bool) $data->final;

        $notificationSent = false;
        if ($final && $correctionChanged && $data->sendNotification) {
            $notificationSent = $this->sendCorrectionNotification($attempt, $teacherComment, (string) $data->notificationContent);
        }

        $this->recordCorrectionHistory($attempt, $questionId, $marks, $teacherComment, (int) ($session?->getId() ?? 0), $final);

        if ($final) {
            $this->removeQuestionToCheck($attempt, $questionId);
            $this->recalculateAttemptScore($attempt, $quiz);
            $this->synchronizeLearnpathTrackingAfterCorrection($attempt, $quiz, $course, $session);
        }

        $this->entityManager->flush();
        if ($final) {
            $this->gradebookStatisticsHelper->refreshExercise($quiz, $course, $session);
        }

        // The correction (including a draft) has now been persisted. Keep the attempt-level
        // marker sticky: another answer in this attempt may already have used AI.
        if ($data->aiAssisted && $this->aiDisclosureHelper->isDisclosureEnabled()) {
            $this->aiDisclosureHelper->markAiAssistedExtraField('track_exercise', $attemptId, true);
        }

        $response = new ExerciseRuntimeCorrection();
        $response->exerciseId = $exerciseId;
        $response->attemptId = $attemptId;
        $response->questionId = $questionId;
        $response->marks = $marks;
        $response->teacherComment = $teacherComment;
        $response->success = true;
        $response->notificationSent = $notificationSent;
        $response->message = $final ? 'Correction saved' : 'Draft saved';
        $response->score = (float) $attempt->getScore();
        $response->maxScore = (float) $attempt->getMaxScore();
        $response->questionsToCheck = $this->parseQuestionIds((string) $attempt->getQuestionsToCheck());
        $response->scoreIsPartial = [] !== $response->questionsToCheck;

        return $response;
    }

    /**
     * Saves only the score of one answer, for the grade-by-question screen. The teacher comment is kept,
     * the question stays in questions_to_check (so the attempt is still pending review), the learning
     * path item is left alone and no notification is sent: the full review releases the result later.
     * The draft history row (final = false) records who scored the answer without marking it reviewed.
     *
     * @param array<string, mixed> $uriVariables
     */
    private function processQuestionScore(ExerciseRuntimeCorrection $data, array $uriVariables): ExerciseRuntimeCorrection
    {
        // Same guard as the exercise report this screen is opened from.
        if (!$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('You are not allowed to grade this exercise.');
        }

        [$course, $session, $exerciseId, $attemptId, $questionId, $quiz, $attempt, $question] = $this->resolveCorrectionTarget(
            (int) ($uriVariables['exerciseId'] ?? 0),
            (int) ($uriVariables['attemptId'] ?? 0),
            (int) ($data->questionId ?? 0),
        );

        $maxScore = (float) $question->getPonderation();
        $marks = (float) $data->marks;
        if (!is_finite($marks) || $marks < 0.0 || $marks > $maxScore) {
            throw new BadRequestHttpException('The score must be between zero and the question maximum score.');
        }

        $rows = $this->getAttemptRows($attemptId, $questionId);
        if ([] === $rows) {
            $rows[] = $this->createEmptyAttemptRow($attempt, $questionId);
        }

        $previousMarks = $this->getCurrentQuestionMarks($rows);
        $teacherComment = (string) $rows[0]->getTeacherComment();

        foreach ($rows as $row) {
            $row
                ->setMarks($marks)
                ->setTms(new DateTime())
            ;
        }

        if ($this->hasScoreChanged($previousMarks, $marks)) {
            $this->recordQuestionScoreUpdateEvent($attempt, $questionId, $previousMarks, $marks);
        }

        $this->recordCorrectionHistory($attempt, $questionId, $marks, $teacherComment, (int) ($session?->getId() ?? 0), false);
        $this->entityManager->flush();

        $this->recalculateAttemptScore($attempt, $quiz);
        $this->entityManager->flush();
        $this->gradebookStatisticsHelper->refreshExercise($quiz, $course, $session);

        $response = new ExerciseRuntimeCorrection();
        $response->exerciseId = $exerciseId;
        $response->attemptId = $attemptId;
        $response->questionId = $questionId;
        $response->marks = $marks;
        $response->teacherComment = $teacherComment;
        $response->success = true;
        $response->message = 'Score saved';
        $response->score = (float) $attempt->getScore();
        $response->maxScore = (float) $attempt->getMaxScore();
        $response->questionsToCheck = $this->parseQuestionIds((string) $attempt->getQuestionsToCheck());
        $response->scoreIsPartial = [] !== $response->questionsToCheck;

        return $response;
    }

    /**
     * The checks shared by the text and the audio correction: the teacher corrects a completed attempt of an
     * exercise of the current course, on a question that needs a manual correction.
     *
     * @return array{0: Course, 1: ?Session, 2: int, 3: int, 4: int, 5: CQuiz, 6: TrackEExercise, 7: CQuizQuestion}
     */
    private function resolveCorrectionTarget(int $exerciseId, int $attemptId, int $questionId): array
    {
        if (null === $this->requestStack->getCurrentRequest()) {
            throw new BadRequestHttpException('The current request is required.');
        }

        if (!$this->canCorrectAttempts()) {
            throw new AccessDeniedHttpException('You are not allowed to correct this exercise attempt.');
        }

        if (!$this->security->getUser() instanceof User) {
            throw new AccessDeniedHttpException('A valid authenticated user is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();

        if ($exerciseId <= 0 || $attemptId <= 0 || $questionId <= 0) {
            throw new BadRequestHttpException('A valid exercise, attempt and question are required.');
        }

        $quiz = $this->getExerciseFromCurrentContext($exerciseId, $course, $session);
        if ($this->gradebookLinkManager->isResourceLocked($course, $session, GradebookLinkResourceResolver::LINK_EXERCISE, (int) $quiz->getIid())) {
            throw new BadRequestHttpException('This exercise is locked by gradebook.');
        }

        $attempt = $this->getCompletedAttempt($attemptId, $quiz, $course, $session);
        $question = $this->getQuestionFromExercise($questionId, $quiz);
        if (!$question instanceof CQuizQuestion) {
            throw new NotFoundHttpException('The requested question was not found in this exercise.');
        }

        if (!$this->isManualCorrectionQuestion($question)) {
            throw new BadRequestHttpException('This question type is not supported by the Vue manual correction flow yet.');
        }

        return [$course, $session, $exerciseId, $attemptId, $questionId, $quiz, $attempt, $question];
    }

    /**
     * Stores the teacher's recorded comment on the question (formerly the recorder of exercise_show.php). A new
     * recording replaces the previous one, which the legacy page hid anyway by only playing the last one.
     *
     * @param array<string, mixed> $uriVariables
     */
    private function processTeacherAudio(array $uriVariables): ExerciseRuntimeCorrection
    {
        if ('true' !== $this->settingsManager->getSetting('exercise.allow_teacher_comment_audio', true)) {
            throw new AccessDeniedHttpException('Audio comments from teachers are disabled.');
        }

        $request = $this->requestStack->getCurrentRequest();
        [, , $exerciseId, $attemptId, $questionId, , $attempt] = $this->resolveCorrectionTarget(
            (int) ($uriVariables['exerciseId'] ?? 0),
            (int) ($uriVariables['attemptId'] ?? 0),
            (int) $request?->request->get('questionId', 0),
        );

        $file = $request?->files->get('audio');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new BadRequestHttpException('A valid audio file is required.');
        }

        if (!str_starts_with((string) $file->getMimeType(), 'audio/')) {
            throw new BadRequestHttpException('Only audio files are accepted.');
        }

        $resourceType = $this->entityManager->getRepository(ResourceType::class)->findOneBy(['title' => 'attempt_feedback']);
        if (!$resourceType instanceof ResourceType) {
            throw new BadRequestHttpException('Missing resource type "attempt_feedback" for audio comments.');
        }

        /** @var User $teacher */
        $teacher = $this->security->getUser();

        $rows = $this->getAttemptRows($attemptId, $questionId);
        $row = $rows[0] ?? $this->createEmptyAttemptRow($attempt, $questionId);

        foreach ($row->getAttemptFeedbacks()->toArray() as $previousFeedback) {
            $previousNode = $previousFeedback->getResourceNode();
            if (null === $previousNode) {
                continue;
            }

            $row->getAttemptFeedbacks()->removeElement($previousFeedback);
            $this->entityManager->remove($previousNode);
        }

        $node = (new ResourceNode())
            ->setTitle('oral_feedback_q'.$questionId.'_u'.$teacher->getId())
            ->setResourceType($resourceType)
            ->setCreator($teacher)
        ;
        $this->entityManager->persist($node);

        $resourceFile = (new ResourceFile())
            ->setResourceNode($node)
            ->setFile($file)
        ;
        $this->entityManager->persist($resourceFile);

        $feedback = (new AttemptFeedback())
            ->setResourceNode($node)
            ->setUser($teacher)
        ;
        $row->addAttemptFeedback($feedback);
        $this->entityManager->persist($feedback);
        $this->entityManager->flush();

        $response = new ExerciseRuntimeCorrection();
        $response->exerciseId = $exerciseId;
        $response->attemptId = $attemptId;
        $response->questionId = $questionId;
        $response->success = true;
        $response->message = 'Audio comment saved';

        return $response;
    }

    private function isManualCorrectionQuestion(CQuizQuestion $question): bool
    {
        return \in_array((int) $question->getType(), [self::FREE_ANSWER, self::ORAL_EXPRESSION, self::UPLOAD_ANSWER, self::ANSWER_IN_OFFICE_DOC, self::ANNOTATION], true);
    }

    private function canCorrectAttempts(): bool
    {
        return $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER');
    }

    private function getExerciseFromCurrentContext(int $exerciseId, Course $course, ?Session $session): CQuiz
    {
        $quiz = $this->quizRepository->find($exerciseId);
        if (!$quiz instanceof CQuiz) {
            throw new NotFoundHttpException('The requested exercise was not found.');
        }

        if (null === $this->quizRepository->findInCourseContext($exerciseId, $course, $session)) {
            throw new AccessDeniedHttpException('The requested exercise does not belong to the current course context.');
        }

        return $quiz;
    }

    private function getCompletedAttempt(int $attemptId, CQuiz $quiz, Course $course, ?Session $session): TrackEExercise
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('attempt')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('attempt.exeId = :attemptId')
            ->andWhere('IDENTITY(attempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->andWhere('attempt.status = :status')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('status', self::STATUS_COMPLETED)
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

        $attempt = $queryBuilder->getQuery()->getOneOrNullResult();
        if (!$attempt instanceof TrackEExercise) {
            throw new NotFoundHttpException('The requested completed attempt was not found.');
        }

        return $attempt;
    }

    private function getQuestionFromExercise(int $questionId, CQuiz $quiz): ?CQuizQuestion
    {
        $relQuestion = $this->entityManager->createQueryBuilder()
            ->select('relQuestion')
            ->addSelect('question')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->andWhere('IDENTITY(relQuestion.question) = :questionId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('questionId', $questionId, Types::INTEGER)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (!$relQuestion instanceof CQuizRelQuestion) {
            return null;
        }

        return $relQuestion->getQuestion();
    }

    /**
     * @return array<int, TrackEAttempt>
     */
    private function getAttemptRows(int $attemptId, int $questionId): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('saved')
            ->from(TrackEAttempt::class, 'saved')
            ->andWhere('IDENTITY(saved.trackExercise) = :attemptId')
            ->andWhere('saved.questionId = :questionId')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->setParameter('questionId', $questionId, Types::INTEGER)
            ->orderBy('saved.position', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return array_values(array_filter($rows, static fn (mixed $row): bool => $row instanceof TrackEAttempt));
    }

    private function createEmptyAttemptRow(TrackEExercise $attempt, int $questionId): TrackEAttempt
    {
        $row = (new TrackEAttempt())
            ->setTrackEExercise($attempt)
            ->setUser($attempt->getUser())
            ->setQuestionId($questionId)
            ->setAnswer('')
            ->setTeacherComment('')
            ->setMarks(0.0)
            ->setPosition(0)
            ->setTms(new DateTime())
            ->setSecondsSpent(0)
        ;

        $this->entityManager->persist($row);

        return $row;
    }

    private function recordCorrectionHistory(TrackEExercise $attempt, int $questionId, float $marks, string $teacherComment, int $sessionId, bool $final): void
    {
        $user = $this->security->getUser();
        $authorId = $user instanceof User ? (int) $user->getId() : 0;

        $recording = (new TrackEAttemptQualify())
            ->setTrackExercise($attempt)
            ->setQuestionId($questionId)
            ->setAuthor($authorId)
            ->setTeacherComment($teacherComment)
            ->setMarks($marks)
            ->setSessionId($sessionId)
            ->setFinal($final)
        ;

        $this->entityManager->persist($recording);
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     */
    private function getCurrentQuestionMarks(array $rows): float
    {
        foreach ($rows as $row) {
            return (float) $row->getMarks();
        }

        return 0.0;
    }

    /**
     * @param array<int, TrackEAttempt> $rows
     */
    private function hasCorrectionChanged(array $rows, float $newMarks, string $newTeacherComment): bool
    {
        foreach ($rows as $row) {
            return $this->hasScoreChanged((float) $row->getMarks(), $newMarks)
                || $row->getTeacherComment() !== $newTeacherComment;
        }

        return 0.0 !== $newMarks || '' !== $newTeacherComment;
    }

    private function hasScoreChanged(float $oldMarks, float $newMarks): bool
    {
        return abs($oldMarks - $newMarks) > 0.00001;
    }

    private function recordQuestionScoreUpdateEvent(TrackEExercise $attempt, int $questionId, float $oldMarks, float $newMarks): void
    {
        if (!class_exists(Event::class) || !\defined('LOG_QUESTION_SCORE_UPDATE') || !\defined('LOG_EXERCISE_ATTEMPT_QUESTION_ID')) {
            return;
        }

        Event::addEvent(
            LOG_QUESTION_SCORE_UPDATE,
            LOG_EXERCISE_ATTEMPT_QUESTION_ID,
            [
                'exe_id' => (int) $attempt->getExeId(),
                'question_id' => $questionId,
                'old_marks' => $oldMarks,
                'new_marks' => $newMarks,
            ],
        );
    }

    private function sendCorrectionNotification(TrackEExercise $attempt, string $teacherComment, string $notificationContent): bool
    {
        $teacher = $this->security->getUser();
        if (!$teacher instanceof User) {
            return false;
        }

        $content = trim($notificationContent);
        if ('' === $content) {
            $content = trim($teacherComment);
        }

        if ('' === $content) {
            return false;
        }

        $subject = $this->translator->trans('Examsheet viewed/corrected/commented by the trainer');

        $this->messageHelper->send(new OutgoingMessage(
            (int) $attempt->getUser()->getId(),
            $subject,
            $content,
            (int) $teacher->getId()
        ));

        return true;
    }

    private function removeQuestionToCheck(TrackEExercise $attempt, int $questionId): void
    {
        $pendingQuestions = array_values(array_filter(
            $this->parseQuestionIds((string) $attempt->getQuestionsToCheck()),
            static fn (int $pendingQuestionId): bool => $pendingQuestionId !== $questionId,
        ));

        $attempt->setQuestionsToCheck(implode(',', $pendingQuestions));
    }

    private function recalculateAttemptScore(TrackEExercise $attempt, CQuiz $quiz): void
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('saved')
            ->from(TrackEAttempt::class, 'saved')
            ->andWhere('IDENTITY(saved.trackExercise) = :attemptId')
            ->setParameter('attemptId', (int) $attempt->getExeId(), Types::INTEGER)
            ->orderBy('saved.questionId', 'ASC')
            ->addOrderBy('saved.position', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $seenQuestions = [];
        $score = 0.0;
        foreach ($rows as $row) {
            if (!$row instanceof TrackEAttempt) {
                continue;
            }

            $questionId = (int) $row->getQuestionId();
            if (isset($seenQuestions[$questionId])) {
                continue;
            }

            $marks = (float) $row->getMarks();
            if (0 === (int) $quiz->getPropagateNeg() && $marks < 0) {
                $seenQuestions[$questionId] = true;

                continue;
            }

            $score += $marks;
            $seenQuestions[$questionId] = true;
        }

        $this->entityManager->flush();

        if (class_exists(QuestionOptionsEvaluationPlugin::class)) {
            $score = QuestionOptionsEvaluationPlugin::create()->applyFormulaToNativeScore(
                (int) $quiz->getIid(),
                (int) $attempt->getExeId(),
                $score,
                (float) $attempt->getMaxScore(),
            );
        }

        $attempt->setScore($score);
    }

    private function synchronizeLearnpathTrackingAfterCorrection(
        TrackEExercise $attempt,
        CQuiz $quiz,
        Course $course,
        ?Session $session,
    ): void {
        $lpId = (int) $attempt->getOrigLpId();
        $lpItemId = (int) $attempt->getOrigLpItemId();
        $lpItemViewId = (int) $attempt->getOrigLpItemViewId();

        if ($lpId <= 0 || $lpItemId <= 0 || $lpItemViewId <= 0) {
            return;
        }

        $lpItem = $this->getValidExerciseLpItem($lpItemId, $lpId, $quiz);
        if (!$lpItem instanceof CLpItem) {
            return;
        }

        $lpItemView = $this->getLpItemViewForAttempt(
            $lpItem,
            $lpItemViewId,
            $lpId,
            $course,
            $session,
            $attempt->getUser(),
        );
        if (!$lpItemView instanceof CLpItemView) {
            return;
        }

        $lpView = $lpItemView->getView();
        $status = $this->getLearnpathExerciseStatus($quiz, $attempt->getScore(), $attempt->getMaxScore());

        $lpItem->setMaxScore((float) $attempt->getMaxScore());
        $lpItemView
            ->setStatus($status)
            ->setScore((float) $attempt->getScore())
            ->setTotalTime((int) $attempt->getExeDuration())
        ;

        $lpView->setLastItem($lpItemId);
        $this->updateLearnpathProgress($lpView);
    }

    private function getValidExerciseLpItem(int $lpItemId, int $lpId, CQuiz $quiz): ?CLpItem
    {
        $lpItem = $this->entityManager->getRepository(CLpItem::class)->find($lpItemId);
        if (!$lpItem instanceof CLpItem) {
            return null;
        }

        if ((int) ($lpItem->getLp()->getIid() ?? 0) !== $lpId) {
            return null;
        }

        if (self::LP_ITEM_TYPE_QUIZ !== (string) $lpItem->getItemType()) {
            return null;
        }

        if ((int) $lpItem->getPath() !== (int) ($quiz->getIid() ?? 0)) {
            return null;
        }

        return $lpItem;
    }

    private function getLpItemViewForAttempt(
        CLpItem $lpItem,
        int $lpItemViewId,
        int $lpId,
        Course $course,
        ?Session $session,
        User $attemptUser,
    ): ?CLpItemView {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('itemView')
            ->addSelect('lpView')
            ->from(CLpItemView::class, 'itemView')
            ->innerJoin('itemView.view', 'lpView')
            ->andWhere('itemView.iid = :lpItemViewId')
            ->andWhere('IDENTITY(itemView.item) = :lpItemId')
            ->andWhere('IDENTITY(lpView.lp) = :lpId')
            ->andWhere('IDENTITY(lpView.course) = :courseId')
            ->andWhere('IDENTITY(lpView.user) = :userId')
            ->setParameter('lpItemViewId', $lpItemViewId, Types::INTEGER)
            ->setParameter('lpItemId', (int) $lpItem->getIid(), Types::INTEGER)
            ->setParameter('lpId', $lpId, Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $attemptUser->getId(), Types::INTEGER)
            ->setMaxResults(1)
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(lpView.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('lpView.session IS NULL');
        }

        $lpItemView = $queryBuilder->getQuery()->getOneOrNullResult();

        return $lpItemView instanceof CLpItemView ? $lpItemView : null;
    }

    private function getLearnpathExerciseStatus(CQuiz $quiz, float $score, float $maxScore): string
    {
        $status = self::STATUS_COMPLETED;
        $passPercentage = $quiz->getPassPercentage();

        if (self::FEEDBACK_TYPE_DIRECT !== (int) $quiz->getFeedbackType() && null !== $passPercentage && $passPercentage > 0) {
            $status = self::LP_STATUS_FAILED;
            $percentage = $maxScore > 0.0 ? ($score / $maxScore) * 100 : 0.0;
            if ($percentage >= (float) $passPercentage) {
                $status = self::LP_STATUS_PASSED;
            }
        }

        return $status;
    }

    /**
     * @return array{completedItems: int, totalItems: int, progress: int, progressMode: string}
     */
    private function updateLearnpathProgress(CLpView $lpView): array
    {
        $lpId = (int) ($lpView->getLp()->getIid() ?? 0);
        if ($lpId <= 0) {
            return ['completedItems' => 0, 'totalItems' => 0, 'progress' => 0, 'progressMode' => '%'];
        }

        $totalItems = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(item.iid)')
            ->from(CLpItem::class, 'item')
            ->andWhere('IDENTITY(item.lp) = :lpId')
            ->andWhere('item.itemType != :directoryType')
            ->setParameter('lpId', $lpId, Types::INTEGER)
            ->setParameter('directoryType', self::LP_ITEM_TYPE_DIR)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        if ($totalItems <= 0) {
            $lpView->setProgress(0);

            return ['completedItems' => 0, 'totalItems' => 0, 'progress' => 0, 'progressMode' => '%'];
        }

        $completedItems = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(DISTINCT item.iid)')
            ->from(CLpItemView::class, 'itemView')
            ->innerJoin('itemView.item', 'item')
            ->andWhere('IDENTITY(itemView.view) = :lpViewId')
            ->andWhere('item.itemType != :directoryType')
            ->andWhere('itemView.status IN (:completedStatuses)')
            ->setParameter('lpViewId', (int) $lpView->getIid(), Types::INTEGER)
            ->setParameter('directoryType', self::LP_ITEM_TYPE_DIR)
            ->setParameter(
                'completedStatuses',
                [self::STATUS_COMPLETED, self::LP_STATUS_PASSED, 'succeeded', 'browsed', self::LP_STATUS_FAILED],
                ArrayParameterType::STRING,
            )
            ->getQuery()
            ->getSingleScalarResult()
        ;

        $progress = max(0, min(100, (int) round(($completedItems / $totalItems) * 100)));
        $lpView->setProgress($progress);

        return [
            'completedItems' => $completedItems,
            'totalItems' => $totalItems,
            'progress' => $progress,
            'progressMode' => '%',
        ];
    }

    /**
     * @return array<int, int>
     */
    private function parseQuestionIds(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (string $id): int => (int) trim($id), preg_split('/[,;]+/', $value) ?: [])));
    }
}
