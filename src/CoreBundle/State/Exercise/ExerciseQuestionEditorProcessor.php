<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionEditor;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Service\Exercise\SelectWordsQuestion;
use Chamilo\CoreBundle\Service\Exercise\SimpleTrueFalseQuestion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestionOption;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use OnlyofficePlugin;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PATHINFO_EXTENSION;
use const PHP_EOL;
use const SYS_PLUGIN_PATH;

/**
 * @implements ProcessorInterface<ExerciseQuestionEditor, ExerciseQuestionEditor>
 */
final readonly class ExerciseQuestionEditorProcessor implements ProcessorInterface
{
    private const UNIQUE_ANSWER = 1;
    private const MULTIPLE_ANSWER = 2;
    private const FILL_IN_BLANKS = 3;
    private const MATCHING = 4;
    private const FREE_ANSWER = 5;
    private const HOT_SPOT = 6;
    private const HOT_SPOT_DELINEATION = 8;
    private const EXERCISE_FEEDBACK_TYPE_DIRECT = 1;
    private const MULTIPLE_ANSWER_COMBINATION = 9;
    private const UNIQUE_ANSWER_NO_OPTION = 10;
    private const MULTIPLE_ANSWER_TRUE_FALSE = 11;
    private const MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE = 12;
    private const ORAL_EXPRESSION = 13;
    private const GLOBAL_MULTIPLE_ANSWER = 14;
    private const MEDIA_QUESTION = 15;
    private const CALCULATED_ANSWER = 16;
    private const UNIQUE_ANSWER_IMAGE = 17;
    private const ANNOTATION = 20;
    private const READING_COMPREHENSION = 21;
    private const MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY = 22;
    private const UPLOAD_ANSWER = 23;
    private const ANSWER_IN_OFFICE_DOC = 30;
    private const PAGE_BREAK = 31;
    private const DRAGGABLE = 18;
    private const MATCHING_DRAGGABLE = 19;
    private const MATCHING_COMBINATION = 24;
    private const MATCHING_DRAGGABLE_COMBINATION = 25;
    private const HOT_SPOT_COMBINATION = 26;
    private const FILL_IN_BLANKS_COMBINATION = 27;
    private const MULTIPLE_ANSWER_DROPDOWN_COMBINATION = 28;
    private const MULTIPLE_ANSWER_DROPDOWN = 29;
    private const UNKNOWN_ANSWER_POSITION = 666;
    private const LP_ITEM_TYPE_QUIZ = 'quiz';

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private CQuizQuestionRepository $questionRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ExerciseQuestionEditor
    {
        if (!$data instanceof ExerciseQuestionEditor) {
            throw new BadRequestHttpException('Invalid exercise question payload.');
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        // The global question bank is not course scoped, so a question manager keeps access
        // even where the course rules would deny it.
        if (!$this->isAllowedToEditHelper->check(coach: true)
            && !$this->security->isGranted('ROLE_QUESTION_MANAGER')) {
            throw new AccessDeniedHttpException('You are not allowed to manage exercise questions in this context.');
        }

        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : (int) ($data->exerciseId ?? 0);
        $quiz = $exerciseId > 0
            ? ($this->quizRepository->findInCourseContext($exerciseId, $course, $session)
                ?? throw new NotFoundHttpException('The requested exercise was not found.'))
            : null;
        if ($quiz instanceof CQuiz && $this->isExerciseReadOnlyFromLearningPath((int) $quiz->getIid())) {
            throw new AccessDeniedHttpException('This exercise is read-only because it is included in a learning path.');
        }

        $questionId = isset($uriVariables['questionId']) ? (int) $uriVariables['questionId'] : (int) ($data->questionId ?? 0);
        $this->assertQuestionTypeAllowedByFeedback($quiz, (int) $data->type);
        $this->validatePayload($data);
        $this->validateAnnotationImageOnCreate($data, $questionId <= 0);
        $this->validateHotspotImageOnCreate($data, $questionId <= 0);
        $this->validateOnlyofficeTemplateOnCreate($data, $questionId <= 0);

        if ($questionId > 0) {
            $question = $quiz instanceof CQuiz
                ? $this->updateQuestion($quiz, $questionId, $data, $course, $session)
                : $this->updateGlobalQuestion($questionId, $data, $course, $session);
        } elseif ($quiz instanceof CQuiz) {
            $question = $this->createQuestion($quiz, $data, $course, $session);
        } else {
            $question = $this->createGlobalQuestion($data, $course, $session);
        }

        $this->entityManager->flush();
        if ($quiz instanceof CQuiz) {
            $this->syncQuestionCategoryMandatory($quiz, $question, $data);

            return $this->buildResponse($operation, $quiz, $question, $course, $session);
        }

        return $this->buildGlobalResponse($operation, $question, $course, $session);
    }

    /**
     * Validate a question payload for trusted internal callers that already
     * resolved course ownership and AccessUrl scope.
     */
    public function validateProgrammaticCreate(CQuiz $quiz, ExerciseQuestionEditor $data): void
    {
        $this->assertQuestionTypeAllowedByFeedback($quiz, (int) $data->type);
        $this->validatePayload($data);
        $this->validateAnnotationImageOnCreate($data, true);
        $this->validateHotspotImageOnCreate($data, true);
        $this->validateOnlyofficeTemplateOnCreate($data, true);
    }

    /**
     * Create a question through the same validation and persistence path used
     * by the Vue editor. Security and course ownership must be checked by the
     * trusted caller before invoking this method.
     */
    public function createProgrammaticQuestion(
        CQuiz $quiz,
        ExerciseQuestionEditor $data,
        Course $course,
        ?Session $session = null,
    ): CQuizQuestion {
        $this->validateProgrammaticCreate($quiz, $data);

        $question = $this->createQuestion($quiz, $data, $course, $session);
        $this->entityManager->flush();

        return $question;
    }

    private function isExerciseReadOnlyFromLearningPath(int $exerciseId): bool
    {
        if ($this->isSettingEnabled('lp.force_edit_exercise_in_lp')) {
            return false;
        }

        return null !== $this->entityManager->createQueryBuilder()
            ->select('lpItem.iid')
            ->from(CLpItem::class, 'lpItem')
            ->andWhere('lpItem.itemType = :itemType')
            ->andWhere('lpItem.path = :exerciseId OR lpItem.ref = :exerciseId')
            ->setParameter('itemType', self::LP_ITEM_TYPE_QUIZ, Types::STRING)
            ->setParameter('exerciseId', (string) $exerciseId, Types::STRING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    private function isSettingEnabled(string $settingName): bool
    {
        $value = $this->settingsManager->getSetting($settingName, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function isHotspotDelineationQuestionAllowed(?CQuiz $quiz): bool
    {
        return $quiz instanceof CQuiz
            && self::EXERCISE_FEEDBACK_TYPE_DIRECT === (int) $quiz->getFeedbackType()
            && $this->isSettingEnabled('enable_quiz_scenario');
    }

    private function assertQuestionTypeAllowedByFeedback(?CQuiz $quiz, int $type): void
    {
        if (self::ANSWER_IN_OFFICE_DOC === $type) {
            if (!$quiz instanceof CQuiz) {
                throw new BadRequestHttpException('OnlyOffice questions must be linked to an exercise.');
            }

            if (!$this->isOnlyofficePluginEnabled()) {
                throw new BadRequestHttpException('OnlyOffice plugin is not enabled.');
            }
        }

        if (!$quiz instanceof CQuiz) {
            return;
        }

        $feedbackType = (int) $quiz->getFeedbackType();
        if (self::EXERCISE_FEEDBACK_TYPE_DIRECT === $feedbackType) {
            if (self::UNIQUE_ANSWER === $type) {
                return;
            }

            if (self::HOT_SPOT_DELINEATION === $type && $this->isHotspotDelineationQuestionAllowed($quiz)) {
                return;
            }

            throw new BadRequestHttpException('Only unique answer and hotspot delineation questions are available in adaptive exercises with immediate feedback.');
        }

        if (self::HOT_SPOT_DELINEATION === $type) {
            throw new BadRequestHttpException('Hotspot delineation questions are only available in adaptive exercises with immediate feedback.');
        }
    }

    private function createQuestion(CQuiz $quiz, ExerciseQuestionEditor $data, Course $course, ?Session $session): CQuizQuestion
    {
        $question = new CQuizQuestion();
        $this->normalizeSimpleTrueFalse($data, $course);
        $this->applyQuestionFields($quiz, $question, $data, $this->getNextQuestionOrder($quiz));
        $question
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;

        $this->questionRepository->create($question);
        $this->addAnnotationImageOnCreate($question, $data);
        $this->addHotspotImageOnCreate($question, $data);
        $this->addOnlyofficeTemplateOnSave($quiz, $question, $data, $course);
        $this->replaceAnswers($question, $data);
        $this->updateQuestionCategory($question, $data, $course, $session);

        $relation = new CQuizRelQuestion();
        $relation
            ->setQuiz($quiz)
            ->setQuestion($question)
            ->setQuestionOrder($this->getNextQuestionOrder($quiz))
        ;
        $this->applyAdaptiveQuestionDestination($relation, $data);
        $this->entityManager->persist($relation);

        return $question;
    }

    private function createGlobalQuestion(ExerciseQuestionEditor $data, Course $course, ?Session $session): CQuizQuestion
    {
        $question = new CQuizQuestion();
        $this->normalizeSimpleTrueFalse($data, $course);
        $this->applyQuestionFields(null, $question, $data, 0);
        $question
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;

        $this->questionRepository->create($question);
        $this->addAnnotationImageOnCreate($question, $data);
        $this->addHotspotImageOnCreate($question, $data);
        $this->replaceAnswers($question, $data);
        $this->updateQuestionCategory($question, $data, $course, $session);

        return $question;
    }

    private function updateGlobalQuestion(int $questionId, ExerciseQuestionEditor $data, Course $course, ?Session $session): CQuizQuestion
    {
        $question = $this->getQuestionFromCurrentContext($questionId, $course, $session);
        $this->assertSelectWordsEditable($question, $data);
        $this->normalizeSimpleTrueFalse($data, $course, $question);
        $this->applyQuestionFields(null, $question, $data, (int) $question->getPosition());
        $this->replaceAnswers($question, $data);
        $this->updateQuestionCategory($question, $data, $course, $session);
        $this->entityManager->persist($question);

        return $question;
    }

    private function updateQuestion(CQuiz $quiz, int $questionId, ExerciseQuestionEditor $data, Course $course, ?Session $session): CQuizQuestion
    {
        $question = $this->getQuestionFromExercise($quiz, $questionId);
        $this->assertSelectWordsEditable($question, $data);
        $this->normalizeSimpleTrueFalse($data, $course, $question);
        $this->applyQuestionFields($quiz, $question, $data, (int) $question->getPosition());
        $this->addOnlyofficeTemplateOnSave($quiz, $question, $data, $course);
        $this->replaceAnswers($question, $data);
        $this->updateQuestionCategory($question, $data, $course, $session);
        $relation = $this->getQuestionRelation($quiz, $question);
        if ($relation instanceof CQuizRelQuestion) {
            $this->applyAdaptiveQuestionDestination($relation, $data);
        }
        $this->entityManager->persist($question);

        return $question;
    }

    private function assertSelectWordsEditable(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        if (SelectWordsQuestion::isMarked($question) !== $data->selectWords) {
            throw new BadRequestHttpException('Duplicate the question to change its word selection format.');
        }
        if ($data->selectWords && $this->hasCalculatedAttempts($question)) {
            throw new BadRequestHttpException('Duplicate this word selection question to edit it after learners have started an attempt.');
        }
    }

    private function normalizeSimpleTrueFalse(ExerciseQuestionEditor $data, Course $course, ?CQuizQuestion $question = null): void
    {
        if (!$data->simpleTrueFalse) {
            return;
        }

        $labels = SimpleTrueFalseQuestion::labels($this->translator, $course->getCourseLanguage());
        if ($question instanceof CQuizQuestion) {
            $existing = $this->getExistingAnswers($question);
            if (!SimpleTrueFalseQuestion::isMarked($question) || 2 !== \count($existing) || 1 !== $existing[0]->getPosition() || 2 !== $existing[1]->getPosition()) {
                throw new BadRequestHttpException('Only an existing simple true/false question can be edited in this mode.');
            }
            // Keep the original course-language labels when editing a copied or shared question.
            $labels = array_map(static fn (CQuizAnswer $answer): string => html_entity_decode($answer->getAnswer(), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $existing);
            if ('' === trim($labels[0]) || '' === trim($labels[1])) {
                throw new BadRequestHttpException('The existing true/false answers are invalid.');
            }
        }
        SimpleTrueFalseQuestion::normalize($data, $labels);
    }

    private function applyQuestionFields(?CQuiz $quiz, CQuizQuestion $question, ExerciseQuestionEditor $data, int $position): void
    {
        $type = (int) $data->type;
        if (!$this->isVueSupportedQuestionType($type)) {
            throw new BadRequestHttpException('This question type is still managed by the legacy exercise tool.');
        }

        $score = $this->calculateQuestionScore($data);
        $isReadingComprehension = self::READING_COMPREHENSION === $type;
        $question
            ->setQuestion(trim($data->title))
            ->setDescription((string) $data->description)
            ->setFeedback($this->isQuestionFeedbackEnabled() ? (string) $data->feedback : $question->getFeedback())
            ->setExtra($this->buildQuestionExtra($type, $data, $question))
            ->setType($type)
            ->setLevel($this->normalizeDifficulty($data->difficulty))
            ->setPosition($position)
            ->setPonderation($score)
            ->setMandatory($this->isStructuralQuestionType($type) || $isReadingComprehension || null === $quiz ? 0 : ($this->isMandatoryQuestionInCategoryEnabled($quiz) && $data->mandatory ? 1 : 0))
            ->setDuration($this->isStructuralQuestionType($type) || $isReadingComprehension ? null : $this->normalizeNullablePositiveInteger($data->duration))
            ->setParentMediaId($this->isStructuralQuestionType($type) || $isReadingComprehension || null === $quiz ? null : $this->normalizeParentMediaId($quiz, $data, $question))
        ;
    }

    private function replaceAnswers(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $existing = $this->getExistingAnswers($question);
        if ($data->simpleTrueFalse && 2 === \count($existing) && 1 === $existing[0]->getPosition() && 2 === $existing[1]->getPosition()) {
            foreach ($this->getCleanAnswers($data) as $index => $answerData) {
                $existing[$index]
                    ->setAnswer($answerData['answer'])
                    ->setCorrect((int) $answerData['correct'])
                    ->setComment($answerData['comment'])
                    ->setPonderation($answerData['score'])
                ;
            }

            return;
        }
        foreach ($existing as $answer) {
            $this->entityManager->remove($answer);
        }

        $type = (int) $data->type;
        if (\in_array($type, [self::FREE_ANSWER, self::ORAL_EXPRESSION, self::ANNOTATION, self::UPLOAD_ANSWER, self::ANSWER_IN_OFFICE_DOC], true) || $this->isStructuralQuestionType($type)) {
            return;
        }

        if ($this->usesHotspot($type)) {
            $this->persistHotspotAnswers($question, $data);

            return;
        }

        if ($this->usesFillBlanks($type)) {
            $this->persistFillBlanksAnswer($question, $data);

            return;
        }

        if (self::CALCULATED_ANSWER === $type) {
            $this->persistCalculatedAnswers($question, $data);

            return;
        }

        if ($this->usesDraggableOrdering($type)) {
            $this->persistDraggableAnswers($question, $data);

            return;
        }

        if ($this->usesMatching($type)) {
            $this->persistMatchingAnswers($question, $data);

            return;
        }

        $optionIidsByPosition = $this->usesTrueFalseOptions($type)
            ? $this->ensureTrueFalseOptions($question, $type)
            : [];

        $answers = $this->normalizeAnswersForType($data, $optionIidsByPosition);
        $position = 1;
        foreach ($answers as $answerData) {
            $answerPosition = true === ($answerData['isUnknown'] ?? false) ? self::UNKNOWN_ANSWER_POSITION : $position;
            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer((string) $answerData['answer'])
                ->setCorrect((int) $answerData['correct'])
                ->setComment((string) $answerData['comment'])
                ->setPonderation((float) $answerData['score'])
                ->setPosition($answerPosition)
            ;
            $this->entityManager->persist($answer);

            if (self::UNKNOWN_ANSWER_POSITION !== $answerPosition) {
                ++$position;
            }
        }
    }

    private function validatePayload(ExerciseQuestionEditor $data): void
    {
        if ('' === trim(strip_tags($data->title))) {
            throw new BadRequestHttpException('The question title is required.');
        }

        if (!$this->isVueSupportedQuestionType((int) $data->type)) {
            throw new BadRequestHttpException('This question type is still managed by the legacy exercise tool.');
        }

        if ($data->selectWords) {
            SelectWordsQuestion::normalize($data);

            return;
        }

        if ($data->simpleTrueFalse) {
            SimpleTrueFalseQuestion::validate($data);

            return;
        }

        $type = (int) $data->type;
        if ($this->usesHotspot($type)) {
            $this->validateHotspotPayload($data);

            return;
        }

        if (\in_array($type, [self::FREE_ANSWER, self::ORAL_EXPRESSION, self::ANNOTATION, self::UPLOAD_ANSWER, self::ANSWER_IN_OFFICE_DOC], true)) {
            if ((float) $data->score <= 0) {
                throw new BadRequestHttpException('Required field.');
            }

            return;
        }

        if (self::CALCULATED_ANSWER === $type) {
            $this->validateCalculatedPayload($data);

            return;
        }

        if ($this->isStructuralQuestionType($type)) {
            return;
        }

        if ($this->usesFillBlanks($type)) {
            $this->validateFillBlanksPayload($data);

            return;
        }

        if ($this->usesDraggableOrdering($type)) {
            $this->validateDraggablePayload($data);

            return;
        }

        if ($this->usesMatching($type)) {
            $this->validateMatchingPayload($data);

            return;
        }

        $answers = $this->getCleanAnswers($data);
        $regularAnswers = array_filter($answers, static fn (array $answer): bool => true !== ($answer['isUnknown'] ?? false));
        if (\count($regularAnswers) < 2) {
            throw new BadRequestHttpException('At least two answers are required.');
        }

        if ($this->usesTrueFalseOptions($type)) {
            foreach ($regularAnswers as $answer) {
                if (!\in_array((int) ($answer['correctChoice'] ?? 0), [1, 2], true)) {
                    throw new BadRequestHttpException('Each true/false answer must have True or False selected.');
                }
            }
        } else {
            $correctAnswers = array_filter($regularAnswers, static fn (array $answer): bool => true === $answer['correct']);
            if ($this->usesSingleCorrectAnswer($type) && 1 !== \count($correctAnswers)) {
                throw new BadRequestHttpException('A unique answer question must have exactly one correct answer.');
            }

            if (!$this->usesSingleCorrectAnswer($type) && 0 === \count($correctAnswers)) {
                throw new BadRequestHttpException('At least one correct answer is required.');
            }
        }

        if (self::MULTIPLE_ANSWER_DROPDOWN === $type) {
            $dropdownScore = 0.0;
            foreach ($regularAnswers as $answer) {
                if (true === ($answer['correct'] ?? false)) {
                    $dropdownScore += max(0.0, (float) ($answer['score'] ?? 0.0));
                }
            }

            if ($dropdownScore <= 0) {
                throw new BadRequestHttpException('Required field.');
            }
        }

        if ($this->usesGlobalScore($type) && (float) $data->globalScore <= 0) {
            throw new BadRequestHttpException('Required field.');
        }

        if ($this->usesTrueFalseScoreOptions($type) && (float) $data->correctScore <= 0) {
            throw new BadRequestHttpException('Required field.');
        }
    }

    private function validateAnnotationImageOnCreate(ExerciseQuestionEditor $data, bool $isCreate): void
    {
        if (self::ANNOTATION !== (int) $data->type || !$isCreate) {
            return;
        }

        if ('' === trim($data->annotationImageData)) {
            throw new BadRequestHttpException('Please select an image');
        }

        $this->decodeAnnotationImage($data);
    }

    private function addAnnotationImageOnCreate(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        if (self::ANNOTATION !== (int) $data->type) {
            return;
        }

        $image = $this->decodeAnnotationImage($data);
        $this->questionRepository->addFileFromString(
            $question,
            $image['fileName'],
            $image['mimeType'],
            $image['content'],
            true
        );
    }

    private function validateHotspotImageOnCreate(ExerciseQuestionEditor $data, bool $isCreate): void
    {
        if (!$this->usesHotspot((int) $data->type) || !$isCreate) {
            return;
        }

        if ('' === trim($data->hotspotImageData)) {
            throw new BadRequestHttpException('Please select an image');
        }

        $this->decodeHotspotImage($data);
    }

    private function addHotspotImageOnCreate(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        if (!$this->usesHotspot((int) $data->type)) {
            return;
        }

        $image = $this->decodeHotspotImage($data);
        $this->questionRepository->addFileFromString(
            $question,
            $image['fileName'],
            $image['mimeType'],
            $image['content'],
            true
        );
    }

    private function validateOnlyofficeTemplateOnCreate(ExerciseQuestionEditor $data, bool $isCreate): void
    {
        if (self::ANSWER_IN_OFFICE_DOC !== (int) $data->type) {
            return;
        }

        if (!$this->isOnlyofficePluginEnabled()) {
            throw new BadRequestHttpException('OnlyOffice plugin is not enabled.');
        }

        if (!$isCreate && '' === trim($data->onlyofficeTemplateData)) {
            return;
        }

        if ('' === trim($data->onlyofficeTemplateData)) {
            throw new BadRequestHttpException('Please select an Office document.');
        }

        $this->decodeOnlyofficeTemplate($data);
    }

    private function addOnlyofficeTemplateOnSave(CQuiz $quiz, CQuizQuestion $question, ExerciseQuestionEditor $data, Course $course): void
    {
        if (self::ANSWER_IN_OFFICE_DOC !== (int) $data->type) {
            return;
        }

        if ('' === trim($data->onlyofficeTemplateData)) {
            if (!$this->questionHasStoredOnlyofficeTemplate($question)) {
                throw new BadRequestHttpException('Please select an Office document.');
            }

            return;
        }

        $template = $this->decodeOnlyofficeTemplate($data);
        $questionId = (int) ($question->getIid() ?? 0);
        if ($questionId <= 0) {
            throw new BadRequestHttpException('A valid exercise question is required to store the Office document.');
        }

        $fileName = 'office_'.$questionId.'.'.$template['extension'];
        $this->questionRepository->addFileFromString(
            $question,
            $fileName,
            $template['mimeType'],
            $template['content'],
            true
        );

        $question->setExtra($fileName);
    }

    private function questionHasStoredOnlyofficeTemplate(CQuizQuestion $question): bool
    {
        $resourceNode = $question->getResourceNode();
        if (null === $resourceNode) {
            return false;
        }

        foreach ($resourceNode->getResourceFiles() as $resourceFile) {
            if ($resourceFile instanceof ResourceFile) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{fileName: string, mimeType: string, extension: string, content: string}
     */
    private function decodeOnlyofficeTemplate(ExerciseQuestionEditor $data): array
    {
        $rawData = trim($data->onlyofficeTemplateData);
        $mimeType = strtolower(trim($data->onlyofficeTemplateMimeType));
        $encodedContent = $rawData;

        if (preg_match('/^data:([^;]+);base64,(.+)$/i', $rawData, $matches)) {
            $mimeType = strtolower($matches[1]);
            $encodedContent = $matches[2];
        }

        $fileName = basename(trim($data->onlyofficeTemplateName));
        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        if (!\in_array($extension, ['doc', 'docx', 'xls', 'xlsx'], true)) {
            throw new BadRequestHttpException('Only DOC, DOCX, XLS or XLSX documents are allowed.');
        }

        $allowedMimeTypes = [
            '',
            'application/octet-stream',
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
        if (!\in_array($mimeType, $allowedMimeTypes, true)) {
            throw new BadRequestHttpException('Only DOC, DOCX, XLS or XLSX documents are allowed.');
        }

        $content = base64_decode($encodedContent, true);
        if (false === $content || '' === $content) {
            throw new BadRequestHttpException('Only DOC, DOCX, XLS or XLSX documents are allowed.');
        }

        return [
            'fileName' => $fileName,
            'mimeType' => $mimeType,
            'extension' => $extension,
            'content' => $content,
        ];
    }

    private function isOnlyofficePluginEnabled(): bool
    {
        try {
            if (!class_exists('OnlyofficePlugin')) {
                $pluginPath = api_get_path(SYS_PLUGIN_PATH).'Onlyoffice/lib/onlyofficePlugin.php';
                if (is_file($pluginPath)) {
                    require_once $pluginPath;
                }
            }

            if (!class_exists('OnlyofficePlugin')) {
                return false;
            }

            $plugin = OnlyofficePlugin::create();
            if (method_exists($plugin, 'isEnabledForCurrentAccessUrl')) {
                return (bool) $plugin->isEnabledForCurrentAccessUrl();
            }

            return 'true' === (string) $plugin->get('enable_onlyoffice_plugin');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{fileName: string, mimeType: string, content: string}
     */
    private function decodeAnnotationImage(ExerciseQuestionEditor $data): array
    {
        return $this->decodeQuestionImage(
            $data->annotationImageData,
            $data->annotationImageMimeType,
            $data->annotationImageName,
            'annotation_image'
        );
    }

    /**
     * @return array{fileName: string, mimeType: string, content: string}
     */
    private function decodeHotspotImage(ExerciseQuestionEditor $data): array
    {
        return $this->decodeQuestionImage(
            $data->hotspotImageData,
            $data->hotspotImageMimeType,
            $data->hotspotImageName,
            'hotspot_image'
        );
    }

    /**
     * @return array{fileName: string, mimeType: string, content: string}
     */
    private function decodeQuestionImage(string $rawData, string $submittedMimeType, string $submittedFileName, string $defaultBaseName): array
    {
        $rawData = trim($rawData);
        $mimeType = strtolower(trim($submittedMimeType));
        $encodedContent = $rawData;

        if (preg_match('/^data:(image\/(?:jpeg|png|gif));base64,(.+)$/i', $rawData, $matches)) {
            $mimeType = strtolower($matches[1]);
            $encodedContent = $matches[2];
        }

        $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif'];
        if (!\in_array($mimeType, $allowedMimeTypes, true)) {
            throw new BadRequestHttpException('Only PNG, JPG or GIF images allowed');
        }

        $content = base64_decode($encodedContent, true);
        if (false === $content || '' === $content) {
            throw new BadRequestHttpException('Only PNG, JPG or GIF images allowed');
        }

        if (false === getimagesizefromstring($content)) {
            throw new BadRequestHttpException('Only PNG, JPG or GIF images allowed');
        }

        $fileName = basename(trim($submittedFileName));
        if ('' === $fileName) {
            $fileName = $defaultBaseName.'.'.$this->getExtensionFromMimeType($mimeType);
        }

        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        if ('jpg' === $extension) {
            $extension = 'jpeg';
        }

        if (!\in_array($extension, ['jpeg', 'png', 'gif'], true)) {
            throw new BadRequestHttpException('Only PNG, JPG or GIF images allowed');
        }

        return [
            'fileName' => $fileName,
            'mimeType' => $mimeType,
            'content' => $content,
        ];
    }

    private function getExtensionFromMimeType(string $mimeType): string
    {
        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            default => 'png',
        };
    }

    private function getQuestionFromExercise(CQuiz $quiz, int $questionId): CQuizQuestion
    {
        $relation = $this->entityManager->createQueryBuilder()
            ->select('relQuestion', 'question')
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

        if (!$relation instanceof CQuizRelQuestion) {
            throw new NotFoundHttpException('The requested question was not found in this exercise.');
        }

        return $relation->getQuestion();
    }

    private function getQuestionFromCurrentContext(int $questionId, Course $course, ?Session $session): CQuizQuestion
    {
        $question = $this->entityManager->getRepository(CQuizQuestion::class)->find($questionId);
        if (!$question instanceof CQuizQuestion || null === $question->getIid()) {
            throw new NotFoundHttpException('The requested question was not found.');
        }

        if ($this->isQuestionInContext($question, $course, $session)) {
            return $question;
        }

        throw new AccessDeniedHttpException('The requested question does not belong to the current course context.');
    }

    private function isQuestionInContext(CQuizQuestion $question, Course $course, ?Session $session): bool
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('question.iid')
            ->from(CQuizQuestion::class, 'question')
            ->leftJoin('question.resourceNode', 'questionNode')
            ->andWhere('question.iid = :questionId')
            ->setParameter('questionId', (int) $question->getIid())
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setMaxResults(1)
        ;

        $existsQuestionLink = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(ResourceLink::class, 'questionLink')
            ->where('questionLink.resourceNode = questionNode')
            ->andWhere('IDENTITY(questionLink.course) = :courseId')
        ;
        $this->applyActiveLinkConstraints($existsQuestionLink, 'questionLink', $session, true);

        $existsViaQuiz = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(CQuizRelQuestion::class, 'scopeRelation')
            ->innerJoin('scopeRelation.quiz', 'scopeQuiz')
            ->innerJoin('scopeQuiz.resourceNode', 'scopeNode')
            ->innerJoin('scopeNode.resourceLinks', 'scopeLinks')
            ->where('scopeRelation.question = question')
            ->andWhere('IDENTITY(scopeLinks.course) = :courseId')
        ;
        $this->applyActiveLinkConstraints($existsViaQuiz, 'scopeLinks', $session, true);

        $queryBuilder->andWhere(
            $queryBuilder->expr()->orX(
                $queryBuilder->expr()->exists($existsQuestionLink->getDQL()),
                $queryBuilder->expr()->exists($existsViaQuiz->getDQL())
            )
        );

        if (null !== $session) {
            $queryBuilder->setParameter('sessionId', (int) $session->getId(), Types::INTEGER);
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    }

    /**
     * @return array<int, CQuizAnswer>
     */
    private function getExistingAnswers(CQuizQuestion $question): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('answer')
            ->from(CQuizAnswer::class, 'answer')
            ->andWhere('IDENTITY(answer.question) = :questionId')
            ->setParameter('questionId', (int) $question->getIid(), Types::INTEGER)
            ->orderBy('answer.position', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    private function hasAnswerContent(string $answer): bool
    {
        if ('' === trim($answer)) {
            return false;
        }

        if (1 === preg_match('/<img\b[^>]*>/i', $answer)) {
            return true;
        }

        return '' !== trim(strip_tags(html_entity_decode($answer, ENT_QUOTES, 'UTF-8')));
    }

    /**
     * @return array<int, array{answer: string, correct: bool, comment: string, score: float, position: int, isUnknown: bool, correctChoice?: int}>
     */
    private function getCleanAnswers(ExerciseQuestionEditor $data): array
    {
        $answers = [];
        foreach ($data->answers as $answer) {
            if (!\is_array($answer)) {
                continue;
            }

            $position = (int) ($answer['position'] ?? 0);
            $isUnknown = true === ($answer['isUnknown'] ?? false) || self::UNKNOWN_ANSWER_POSITION === $position;
            $answerText = trim((string) ($answer['answer'] ?? ''));
            if (!$this->hasAnswerContent($answerText) && !$isUnknown) {
                continue;
            }

            if ($isUnknown && '' === $answerText) {
                $answerText = 'Don\'t know';
            }

            $score = (float) ($answer['score'] ?? 0.0);
            $answers[] = [
                'answer' => $answerText,
                'correct' => !$isUnknown && true === ($answer['correct'] ?? false),
                'correctChoice' => (int) ($answer['correctChoice'] ?? 0),
                'comment' => (string) ($answer['comment'] ?? ''),
                'score' => $isUnknown ? 0.0 : $score,
                'position' => $isUnknown ? self::UNKNOWN_ANSWER_POSITION : $position,
                'isUnknown' => $isUnknown,
            ];
        }

        return $answers;
    }

    private function updateQuestionCategory(
        CQuizQuestion $question,
        ExerciseQuestionEditor $data,
        ?Course $course,
        ?Session $session,
    ): void {
        $categories = $question->getCategories();
        foreach ($categories as $category) {
            if ($category instanceof CQuizQuestionCategory) {
                $question->removeCategory($category);
            }
        }

        $categoryId = (int) $data->categoryId;
        if ($categoryId <= 0) {
            return;
        }

        $category = $this->getQuestionCategory($categoryId, $course, $session);
        $question->addCategory($category);
    }

    private function syncQuestionCategoryMandatory(CQuiz $quiz, CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $questionId = (int) ($question->getIid() ?? 0);
        if ($questionId <= 0 || !$this->hasMandatoryQuestionCategoryColumn()) {
            return;
        }

        $mandatory = $this->isMandatoryQuestionInCategoryEnabled($quiz) && $data->mandatory ? 1 : 0;
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE c_quiz_question_rel_category SET mandatory = :mandatory WHERE question_id = :questionId',
            [
                'mandatory' => $mandatory,
                'questionId' => $questionId,
            ],
            [
                'mandatory' => Types::INTEGER,
                'questionId' => Types::INTEGER,
            ]
        );
    }

    private function isMandatoryQuestionInCategoryEnabled(CQuiz $quiz): bool
    {
        return 5 === (int) ($quiz->getQuestionSelectionType() ?? 0)
            && 'true' === $this->settingsManager->getSetting('exercise.allow_mandatory_question_in_category', true)
            && $this->hasMandatoryQuestionCategoryColumn();
    }

    private function hasMandatoryQuestionCategoryColumn(): bool
    {
        try {
            return $this->entityManager
                ->getConnection()
                ->createSchemaManager()
                ->introspectTable('c_quiz_question_rel_category')
                ->hasColumn('mandatory')
            ;
        } catch (Throwable) {
            return false;
        }
    }

    private function getQuestionCategory(int $categoryId, ?Course $course, ?Session $session): CQuizQuestionCategory
    {
        $category = $this->entityManager->getRepository(CQuizQuestionCategory::class)->find($categoryId);
        if (!$category instanceof CQuizQuestionCategory) {
            throw new BadRequestHttpException('The requested question category was not found.');
        }

        if (null === $course) {
            return $category;
        }

        if ($this->isQuestionCategoryInContext($categoryId, $course, $session)) {
            return $category;
        }

        throw new AccessDeniedHttpException('The requested question category does not belong to the current course context.');
    }

    private function isQuestionCategoryInContext(int $categoryId, Course $course, ?Session $session): bool
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('category.iid')
            ->from(CQuizQuestionCategory::class, 'category')
            ->innerJoin('category.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('category.iid = :categoryId')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('categoryId', $categoryId, Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setMaxResults(1)
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('(IDENTITY(links.session) = :sessionId OR links.session IS NULL)')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('links.session IS NULL');
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    }

    private function normalizeDifficulty(int $difficulty): int
    {
        if ($difficulty < 1) {
            return 1;
        }

        if ($difficulty > 5) {
            return 5;
        }

        return $difficulty;
    }

    private function normalizeParentMediaId(CQuiz $quiz, ExerciseQuestionEditor $data, CQuizQuestion $question): ?int
    {
        $mediaId = (int) $data->parentMediaId;
        if ($mediaId <= 0) {
            return null;
        }

        if (null !== $question->getIid() && $mediaId === (int) $question->getIid()) {
            throw new BadRequestHttpException('A question cannot be attached to itself as media.');
        }

        $mediaQuestion = $this->questionRepository->find($mediaId);
        if (!$mediaQuestion instanceof CQuizQuestion || self::MEDIA_QUESTION !== (int) $mediaQuestion->getType()) {
            return null;
        }

        if (!$this->isQuestionInExercise($quiz, $mediaId)) {
            throw new AccessDeniedHttpException('The selected media question does not belong to this exercise.');
        }

        return $mediaId;
    }

    private function isQuestionInExercise(CQuiz $quiz, int $questionId): bool
    {
        $result = $this->entityManager->createQueryBuilder()
            ->select('relQuestion.iid')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->andWhere('IDENTITY(relQuestion.question) = :questionId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('questionId', $questionId, Types::INTEGER)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return null !== $result;
    }

    private function getFirstCategoryId(CQuizQuestion $question): int
    {
        foreach ($question->getCategories() as $category) {
            if ($category instanceof CQuizQuestionCategory && null !== $category->getIid()) {
                return (int) $category->getIid();
            }
        }

        return 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getResponseAnswers(CQuizQuestion $question): array
    {
        $items = [];
        $type = (int) $question->getType();
        if ($this->usesFillBlanks($type)) {
            return [];
        }

        $optionPositionsByIid = $this->getQuestionOptionPositionsByIid($question);
        foreach ($this->getExistingAnswers($question) as $answer) {
            $correctValue = (int) $answer->getCorrect();
            $correctChoice = $this->usesTrueFalseOptions($type)
                ? (int) ($optionPositionsByIid[$correctValue] ?? $correctValue)
                : null;

            $items[] = [
                'id' => $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'correct' => $this->usesTrueFalseOptions($type) ? 1 === $correctChoice : 1 === $correctValue,
                'correctChoice' => $this->usesTrueFalseOptions($type) ? $correctChoice : null,
                'comment' => (string) $answer->getComment(),
                'score' => (float) $answer->getPonderation(),
                'position' => (int) $answer->getPosition(),
                'isUnknown' => self::UNKNOWN_ANSWER_POSITION === (int) $answer->getPosition(),
            ];
        }

        return $items;
    }

    /**
     * @return array{questionCount: int, totalScore: float}
     */
    private function getQuestionSummary(CQuiz $quiz): array
    {
        $questions = $this->entityManager->createQueryBuilder()
            ->select('question.ponderation')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->getQuery()
            ->getArrayResult()
        ;

        $totalScore = 0.0;
        foreach ($questions as $question) {
            $totalScore += (float) ($question['ponderation'] ?? 0.0);
        }

        return [
            'questionCount' => \count($questions),
            'totalScore' => $totalScore,
        ];
    }

    private function calculateQuestionScore(ExerciseQuestionEditor $data): float
    {
        if ($data->selectWords) {
            return $data->score;
        }
        $type = (int) $data->type;
        if ($this->isStructuralQuestionType($type)) {
            return 0.0;
        }

        if ($this->usesHotspot($type)) {
            if (self::HOT_SPOT_COMBINATION === $type) {
                return max(0.0, (float) $data->globalScore);
            }

            $score = 0.0;
            foreach ($this->getCleanHotspotItems($data) as $item) {
                $score += max(0.0, (float) ($item['score'] ?? 0.0));
            }

            return $score;
        }

        if (\in_array($type, [self::FREE_ANSWER, self::ORAL_EXPRESSION, self::ANNOTATION, self::UPLOAD_ANSWER, self::ANSWER_IN_OFFICE_DOC], true)) {
            return max(0.0, (float) $data->score);
        }

        if (self::CALCULATED_ANSWER === $type) {
            return array_sum(array_column($this->getCleanCalculatedFormulas($data), 'score'));
        }

        if (self::FILL_IN_BLANKS === $type) {
            return $this->calculateFillBlanksScore($data);
        }

        if (self::FILL_IN_BLANKS_COMBINATION === $type) {
            return max(0.0, (float) $data->globalScore);
        }

        if ($this->usesDraggableOrdering($type)) {
            $score = 0.0;
            foreach ($this->getCleanDraggableItems($data) as $item) {
                $score += max(0.0, (float) ($item['score'] ?? 0.0));
            }

            return $score;
        }

        if ($this->usesMatching($type)) {
            if (\in_array($type, [self::MATCHING_COMBINATION, self::MATCHING_DRAGGABLE_COMBINATION], true)) {
                return max(0.0, (float) $data->globalScore);
            }

            $score = 0.0;
            foreach ($this->getCleanMatchingPairs($data) as $pair) {
                $score += max(0.0, (float) ($pair['score'] ?? 0.0));
            }

            return $score;
        }

        if (\in_array($type, [self::MULTIPLE_ANSWER_TRUE_FALSE, self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY], true)) {
            $regularAnswerCount = \count(array_filter(
                $this->getCleanAnswers($data),
                static fn (array $answer): bool => true !== ($answer['isUnknown'] ?? false)
            ));

            return max(0.0, (float) $data->correctScore) * max(1, $regularAnswerCount);
        }

        if ($this->usesGlobalScore($type)) {
            return max(0.0, (float) $data->globalScore);
        }

        $score = 0.0;
        foreach ($this->getCleanAnswers($data) as $answer) {
            if (true === $answer['correct'] && $answer['score'] > 0) {
                $score += $answer['score'];
            }
        }

        if ($score > 0) {
            return $score;
        }

        return max(0.0, (float) $data->score);
    }

    private function getNextQuestionOrder(CQuiz $quiz): int
    {
        $result = $this->entityManager->createQueryBuilder()
            ->select('MAX(relQuestion.questionOrder)')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $result + 1;
    }

    private function normalizeNullablePositiveInteger(?int $value): ?int
    {
        if (null === $value || $value <= 0) {
            return null;
        }

        return $value;
    }

    private function isVueSupportedQuestionType(int $type): bool
    {
        return \in_array($type, [
            self::UNIQUE_ANSWER,
            self::MULTIPLE_ANSWER,
            self::FILL_IN_BLANKS,
            self::MATCHING,
            self::FREE_ANSWER,
            self::HOT_SPOT,
            self::HOT_SPOT_DELINEATION,
            self::ORAL_EXPRESSION,
            self::MULTIPLE_ANSWER_COMBINATION,
            self::UNIQUE_ANSWER_NO_OPTION,
            self::MULTIPLE_ANSWER_TRUE_FALSE,
            self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE,
            self::GLOBAL_MULTIPLE_ANSWER,
            self::MEDIA_QUESTION,
            self::CALCULATED_ANSWER,
            self::UNIQUE_ANSWER_IMAGE,
            self::ANNOTATION,
            self::READING_COMPREHENSION,
            self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY,
            self::UPLOAD_ANSWER,
            self::ANSWER_IN_OFFICE_DOC,
            self::DRAGGABLE,
            self::MATCHING_DRAGGABLE,
            self::MATCHING_COMBINATION,
            self::MATCHING_DRAGGABLE_COMBINATION,
            self::HOT_SPOT_COMBINATION,
            self::FILL_IN_BLANKS_COMBINATION,
            self::MULTIPLE_ANSWER_DROPDOWN_COMBINATION,
            self::MULTIPLE_ANSWER_DROPDOWN,
            self::PAGE_BREAK,
        ], true);
    }

    private function getQuestionTypeLabel(int $type): string
    {
        return match ($type) {
            self::UNIQUE_ANSWER => 'Unique answer',
            self::MULTIPLE_ANSWER => 'Multiple answer',
            self::FILL_IN_BLANKS => 'Fill in blanks',
            self::MATCHING => 'Matching',
            self::FREE_ANSWER => 'Open question',
            self::HOT_SPOT => 'Hotspot',
            self::HOT_SPOT_DELINEATION => 'Hotspot delineation',
            self::ORAL_EXPRESSION => 'Oral expression',
            self::MULTIPLE_ANSWER_COMBINATION => 'Exact Selection',
            self::UNIQUE_ANSWER_NO_OPTION => 'Unique answer with unknown',
            self::MULTIPLE_ANSWER_TRUE_FALSE => 'Multiple answer true/false',
            self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE => 'Multiple answer combination true/false',
            self::GLOBAL_MULTIPLE_ANSWER => 'Global multiple answer',
            self::MEDIA_QUESTION => 'Media question',
            self::CALCULATED_ANSWER => 'Calculated answer',
            self::UNIQUE_ANSWER_IMAGE => 'Unique answer with images',
            self::ANNOTATION => 'Annotation',
            self::READING_COMPREHENSION => 'Reading comprehension',
            self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY => 'Multiple answer true/false with degree of certainty',
            self::UPLOAD_ANSWER => 'Upload answer',
            self::ANSWER_IN_OFFICE_DOC => 'Answer in Office document',
            self::DRAGGABLE => 'Sequence ordering',
            self::MATCHING_DRAGGABLE => 'Matching draggable',
            self::MATCHING_COMBINATION => 'Matching combination',
            self::MATCHING_DRAGGABLE_COMBINATION => 'Matching draggable combination',
            self::HOT_SPOT_COMBINATION => 'Hotspot combination',
            self::FILL_IN_BLANKS_COMBINATION => 'Fill in blanks combination',
            self::MULTIPLE_ANSWER_DROPDOWN_COMBINATION => 'Multiple answer dropdown combination',
            self::MULTIPLE_ANSWER_DROPDOWN => 'Multiple answer dropdown',
            self::PAGE_BREAK => 'Page break',
            default => 'Question',
        };
    }

    private function isAdaptiveScenarioQuestionType(int $type): bool
    {
        return \in_array($type, [self::UNIQUE_ANSWER, self::HOT_SPOT_DELINEATION], true);
    }

    private function usesSingleCorrectAnswer(int $type): bool
    {
        return \in_array($type, [self::UNIQUE_ANSWER, self::UNIQUE_ANSWER_NO_OPTION, self::UNIQUE_ANSWER_IMAGE, self::READING_COMPREHENSION], true);
    }

    private function usesGlobalScore(int $type): bool
    {
        return \in_array($type, [self::MULTIPLE_ANSWER_COMBINATION, self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE, self::GLOBAL_MULTIPLE_ANSWER, self::FILL_IN_BLANKS_COMBINATION, self::MATCHING_COMBINATION, self::MATCHING_DRAGGABLE_COMBINATION, self::HOT_SPOT_COMBINATION, self::MULTIPLE_ANSWER_DROPDOWN_COMBINATION], true);
    }

    private function usesTrueFalseOptions(int $type): bool
    {
        return \in_array($type, [self::MULTIPLE_ANSWER_TRUE_FALSE, self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE, self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY], true);
    }

    private function usesTrueFalseScoreOptions(int $type): bool
    {
        return \in_array($type, [self::MULTIPLE_ANSWER_TRUE_FALSE, self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY], true);
    }

    private function buildTrueFalseExtra(ExerciseQuestionEditor $data): string
    {
        return implode(':', [
            (string) (float) $data->correctScore,
            (string) (float) $data->wrongScore,
            (string) (float) $data->unknownScore,
        ]);
    }

    /**
     * @return array<int, array{answer: string, correct: bool, comment: string, score: float, position: int, isUnknown: bool, correctChoice?: int}>
     */
    private function normalizeAnswersForType(ExerciseQuestionEditor $data, array $optionIidsByPosition = []): array
    {
        $type = (int) $data->type;
        if (\in_array($type, [self::FREE_ANSWER, self::ORAL_EXPRESSION, self::ANNOTATION, self::UPLOAD_ANSWER, self::CALCULATED_ANSWER], true) || $this->isStructuralQuestionType($type) || $this->usesHotspot($type) || $this->usesFillBlanks($type) || $this->usesMatching($type) || $this->usesDraggableOrdering($type)) {
            return [];
        }

        $answers = $this->getCleanAnswers($data);

        if (self::UNIQUE_ANSWER_NO_OPTION === $type) {
            $hasUnknownAnswer = false;
            foreach ($answers as &$answer) {
                if (true === $answer['isUnknown']) {
                    $answer['correct'] = false;
                    $answer['score'] = 0.0;
                    $answer['position'] = self::UNKNOWN_ANSWER_POSITION;
                    $hasUnknownAnswer = true;
                }
            }
            unset($answer);

            if (!$hasUnknownAnswer) {
                $answers[] = [
                    'answer' => 'Don\'t know',
                    'correct' => false,
                    'correctChoice' => 0,
                    'comment' => '',
                    'score' => 0.0,
                    'position' => self::UNKNOWN_ANSWER_POSITION,
                    'isUnknown' => true,
                ];
            }
        }

        if ($this->usesTrueFalseOptions($type)) {
            foreach ($answers as $index => &$answer) {
                $choicePosition = (int) ($answer['correctChoice'] ?? 1);
                if (!\in_array($choicePosition, [1, 2], true)) {
                    $choicePosition = 1;
                }

                $answer['correct'] = (int) ($optionIidsByPosition[$choicePosition] ?? $choicePosition);
                $answer['score'] = self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE === $type && 0 === $index
                    ? max(0.0, (float) $data->globalScore)
                    : 0.0;
            }
            unset($answer);
        }

        if (self::MULTIPLE_ANSWER_COMBINATION === $type) {
            $globalScore = max(0.0, (float) $data->globalScore);
            foreach ($answers as $index => &$answer) {
                $answer['score'] = 0 === $index ? $globalScore : 0.0;
            }
            unset($answer);
        }

        if (self::MULTIPLE_ANSWER_DROPDOWN_COMBINATION === $type) {
            foreach ($answers as &$answer) {
                $answer['score'] = 0.0;
            }
            unset($answer);
        }

        if (self::MULTIPLE_ANSWER_DROPDOWN === $type) {
            foreach ($answers as &$answer) {
                if (true !== $answer['correct']) {
                    $answer['score'] = 0.0;
                }
            }
            unset($answer);
        }

        if (self::GLOBAL_MULTIPLE_ANSWER === $type) {
            $correctCount = 0;
            foreach ($answers as $answer) {
                if (true === $answer['correct']) {
                    ++$correctCount;
                }
            }

            $correctScore = $correctCount > 0 ? max(0.0, (float) $data->globalScore) / $correctCount : 0.0;
            foreach ($answers as &$answer) {
                $answer['score'] = true === $answer['correct']
                    ? abs($correctScore)
                    : (true === $data->noNegativeScore ? 0.0 : -abs($correctScore));
            }
            unset($answer);
        }

        return $answers;
    }

    /**
     * @return array<int, int>
     */
    private function ensureTrueFalseOptions(CQuizQuestion $question, int $type): array
    {
        $expectedTitles = self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === $type
            ? [1 => 'True', 2 => 'False', 3 => '50%', 4 => '60%', 5 => '70%', 6 => '80%', 7 => '90%', 8 => '100%']
            : [1 => 'True', 2 => 'False', 3 => 'Don\'t know'];

        $optionIidsByPosition = [];
        foreach ($question->getOptions() as $option) {
            if (!$option instanceof CQuizQuestionOption || null === $option->getIid()) {
                continue;
            }

            $optionIidsByPosition[(int) $option->getPosition()] = (int) $option->getIid();
        }

        foreach ($expectedTitles as $position => $title) {
            if (isset($optionIidsByPosition[$position])) {
                continue;
            }

            $option = new CQuizQuestionOption();
            $option
                ->setQuestion($question)
                ->setTitle($title)
                ->setPosition((int) $position)
            ;
            $this->entityManager->persist($option);
            $this->entityManager->flush();
            $optionIidsByPosition[$position] = (int) $option->getIid();
        }

        ksort($optionIidsByPosition);

        return $optionIidsByPosition;
    }

    /**
     * @return array<int, int>
     */
    private function getQuestionOptionPositionsByIid(CQuizQuestion $question): array
    {
        $items = [];
        foreach ($question->getOptions() as $option) {
            if (!$option instanceof CQuizQuestionOption || null === $option->getIid()) {
                continue;
            }

            $items[(int) $option->getIid()] = (int) $option->getPosition();
        }

        return $items;
    }

    /**
     * @param array<int, array<string, mixed>> $answers
     */
    private function hasNoNegativeScore(array $answers): bool
    {
        foreach ($answers as $answer) {
            if (true === ($answer['correct'] ?? false)) {
                continue;
            }

            if (0.0 === (float) ($answer['score'] ?? 0.0)) {
                return true;
            }
        }

        return false;
    }

    private function isQuestionFeedbackEnabled(): bool
    {
        $value = $this->settingsManager->getSetting('exercise.allow_quiz_question_feedback', true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function isImageZoomEnabled(): bool
    {
        $value = $this->settingsManager->getSetting('exercise.quiz_image_zoom', true);
        if (\is_array($value)) {
            return isset($value['options']) || true === ($value['value'] ?? false) || '1' === (string) ($value['value'] ?? '');
        }

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    /**
     * @return array<int, array{label: string, value: int}>
     */
    private function getCategoryOptions(Course $course, ?Session $session): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('category')
            ->from(CQuizQuestionCategory::class, 'category')
            ->innerJoin('category.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('courseId', (int) $course->getId())
            ->orderBy('category.title', 'ASC')
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('(IDENTITY(links.session) = :sessionId OR links.session IS NULL)')
                ->setParameter('sessionId', (int) $session->getId())
            ;
        } else {
            $queryBuilder->andWhere('links.session IS NULL');
        }

        $items = [];
        foreach ($queryBuilder->getQuery()->getResult() as $category) {
            if (!$category instanceof CQuizQuestionCategory || null === $category->getIid()) {
                continue;
            }

            $items[] = [
                'label' => $category->getTitle(),
                'value' => (int) $category->getIid(),
            ];
        }

        return $items;
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private function getTrueFalseScores(CQuizQuestion $question): array
    {
        $scores = explode(':', (string) $question->getExtra());

        return [
            (float) ($scores[0] ?? 1.0),
            (float) ($scores[1] ?? -0.5),
            (float) ($scores[2] ?? 0.0),
        ];
    }

    private function buildQuestionExtra(int $type, ExerciseQuestionEditor $data, CQuizQuestion $question): ?string
    {
        if ($data->selectWords) {
            return SelectWordsQuestion::MARKER;
        }
        if ($data->simpleTrueFalse) {
            return SimpleTrueFalseQuestion::MARKER;
        }
        if ($this->usesTrueFalseScoreOptions($type)) {
            if (self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === $type) {
                return implode(':', [
                    (string) (float) $data->correctScore,
                    (string) (float) $data->wrongScore,
                    '0',
                ]);
            }

            return $this->buildTrueFalseExtra($data);
        }

        if ($this->usesFillBlanks($type)) {
            return $data->fillBlanksCaseInsensitive ? 'case:false' : null;
        }

        if ($this->usesDraggableOrdering($type)) {
            return \in_array($data->matchingOrientation, ['h', 'v'], true) ? $data->matchingOrientation : 'h';
        }

        return SimpleTrueFalseQuestion::MARKER === $question->getExtra() ? null : $question->getExtra();
    }

    private function validateDraggablePayload(ExerciseQuestionEditor $data): void
    {
        $items = $this->getCleanDraggableItems($data);

        if (\count($items) < 2) {
            throw new BadRequestHttpException('At least two draggable items are required.');
        }

        $validPositions = range(1, \count($items));
        foreach ($items as $item) {
            if (!\in_array((int) ($item['targetPosition'] ?? 0), $validPositions, true)) {
                throw new BadRequestHttpException('Each draggable item must be linked to a valid target position.');
            }
        }

        if ($this->calculateQuestionScore($data) <= 0) {
            throw new BadRequestHttpException('Required field.');
        }
    }

    private function persistDraggableAnswers(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $items = $this->getCleanDraggableItems($data);
        $position = 1;

        foreach ($items as $index => $_item) {
            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer((string) ($index + 1))
                ->setCorrect(0)
                ->setComment('')
                ->setPonderation(0.0)
                ->setPosition($position)
            ;
            $this->entityManager->persist($answer);
            ++$position;
        }

        foreach ($items as $item) {
            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer((string) $item['answer'])
                ->setCorrect((int) $item['targetPosition'])
                ->setComment((string) $item['comment'])
                ->setPonderation((float) $item['score'])
                ->setPosition($position)
            ;
            $this->entityManager->persist($answer);
            ++$position;
        }
    }

    /**
     * @return array<int, array{answer: string, targetPosition: int, comment: string, score: float, position: int}>
     */
    private function getCleanDraggableItems(ExerciseQuestionEditor $data): array
    {
        $items = [];
        foreach ($data->draggableItems as $index => $item) {
            if (!\is_array($item)) {
                continue;
            }

            $answer = trim((string) ($item['answer'] ?? ''));
            if ('' === $answer) {
                continue;
            }

            $items[] = [
                'answer' => $answer,
                'targetPosition' => max(1, (int) ($item['targetPosition'] ?? ($index + 1))),
                'comment' => (string) ($item['comment'] ?? ''),
                'score' => max(0.0, (float) ($item['score'] ?? 0.0)),
                'position' => \count($items) + 1,
            ];
        }

        return $items;
    }

    private function validateMatchingPayload(ExerciseQuestionEditor $data): void
    {
        $options = $this->getCleanMatchingOptions($data);
        $pairs = $this->getCleanMatchingPairs($data);

        if (\count($options) < 2) {
            throw new BadRequestHttpException('At least two matching options are required.');
        }

        if (\count($pairs) < 2) {
            throw new BadRequestHttpException('At least two matching pairs are required.');
        }

        $optionLocalIds = array_column($options, 'localId');
        foreach ($pairs as $pair) {
            if (!\in_array((string) ($pair['optionLocalId'] ?? ''), $optionLocalIds, true)) {
                throw new BadRequestHttpException('Each matching pair must be linked to a valid option.');
            }
        }

        if ($this->calculateQuestionScore($data) <= 0) {
            throw new BadRequestHttpException('Required field.');
        }
    }

    private function persistMatchingAnswers(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $options = $this->getCleanMatchingOptions($data);
        $pairs = $this->getCleanMatchingPairs($data);
        $optionIidsByLocalId = [];
        $position = 1;

        foreach ($options as $index => $optionData) {
            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer((string) $optionData['answer'])
                ->setCorrect(0)
                ->setComment('')
                ->setPonderation(0.0)
                ->setPosition($position)
            ;
            $this->entityManager->persist($answer);
            $optionIidsByLocalId[(string) $optionData['localId']] = $answer;
            ++$position;
        }

        $this->entityManager->flush();

        $optionIids = [];
        foreach ($optionIidsByLocalId as $localId => $answer) {
            if ($answer instanceof CQuizAnswer && null !== $answer->getIid()) {
                $optionIids[$localId] = (int) $answer->getIid();
            }
        }

        foreach ($pairs as $pairData) {
            $optionLocalId = (string) ($pairData['optionLocalId'] ?? '');
            $correctOptionIid = (int) ($optionIids[$optionLocalId] ?? 0);
            if ($correctOptionIid <= 0) {
                throw new BadRequestHttpException('Each matching pair must be linked to a valid option.');
            }

            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer((string) $pairData['answer'])
                ->setCorrect($correctOptionIid)
                ->setComment((string) $pairData['comment'])
                ->setPonderation(\in_array((int) $data->type, [self::MATCHING_COMBINATION, self::MATCHING_DRAGGABLE_COMBINATION], true) ? 0.0 : (float) $pairData['score'])
                ->setPosition($position)
            ;
            $this->entityManager->persist($answer);
            ++$position;
        }
    }

    /**
     * @return array<int, array{localId: string, answer: string, position: int}>
     */
    private function getCleanMatchingOptions(ExerciseQuestionEditor $data): array
    {
        $options = [];
        foreach ($data->matchingOptions as $index => $option) {
            if (!\is_array($option)) {
                continue;
            }

            $answer = trim((string) ($option['answer'] ?? ''));
            if ('' === $answer) {
                continue;
            }

            $localId = trim((string) ($option['localId'] ?? ''));
            if ('' === $localId) {
                $localId = 'option-'.($index + 1);
            }

            $options[] = [
                'localId' => $localId,
                'answer' => $answer,
                'position' => \count($options) + 1,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{answer: string, optionLocalId: string, comment: string, score: float, position: int}>
     */
    private function getCleanMatchingPairs(ExerciseQuestionEditor $data): array
    {
        $pairs = [];
        foreach ($data->matchingPairs as $index => $pair) {
            if (!\is_array($pair)) {
                continue;
            }

            $answer = trim((string) ($pair['answer'] ?? ''));
            if ('' === $answer) {
                continue;
            }

            $pairs[] = [
                'answer' => $answer,
                'optionLocalId' => (string) ($pair['optionLocalId'] ?? ''),
                'comment' => (string) ($pair['comment'] ?? ''),
                'score' => max(0.0, (float) ($pair['score'] ?? 0.0)),
                'position' => \count($pairs) + 1,
            ];
        }

        return $pairs;
    }

    private function addMatchingData(ExerciseQuestionEditor $response, CQuizQuestion $question): void
    {
        $type = (int) $question->getType();
        if (!$this->usesMatching($type)) {
            return;
        }

        $data = $this->buildMatchingData($question);
        $response->matchingOptions = $data['options'];
        $response->matchingPairs = $data['pairs'];
        $response->answers = [];
        $response->score = (float) $question->getPonderation();
    }

    /**
     * @return array{options: array<int, array<string, mixed>>, pairs: array<int, array<string, mixed>>}
     */
    private function buildMatchingData(CQuizQuestion $question): array
    {
        $options = [];
        $optionsByIid = [];
        $pairs = [];

        foreach ($this->getExistingAnswers($question) as $answer) {
            $correct = (int) ($answer->getCorrect() ?? 0);
            if ($correct <= 0) {
                $option = [
                    'id' => (int) $answer->getIid(),
                    'localId' => 'option-'.(int) $answer->getPosition(),
                    'label' => $this->getMatchingOptionLabel(\count($options) + 1),
                    'answer' => $answer->getAnswer(),
                    'position' => (int) $answer->getPosition(),
                ];
                $options[] = $option;
                $optionsByIid[(int) $answer->getIid()] = $option;

                continue;
            }

            $pairs[] = [
                'id' => (int) $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'optionId' => $correct,
                'optionLocalId' => '',
                'comment' => (string) $answer->getComment(),
                'score' => (float) $answer->getPonderation(),
                'position' => (int) $answer->getPosition(),
            ];
        }

        foreach ($pairs as &$pair) {
            $optionId = (int) ($pair['optionId'] ?? 0);
            if (isset($optionsByIid[$optionId])) {
                $pair['optionLocalId'] = (string) $optionsByIid[$optionId]['localId'];
            }
        }
        unset($pair);

        return ['options' => $options, 'pairs' => $pairs];
    }

    private function getMatchingOptionLabel(int $position): string
    {
        if ($position >= 1 && $position <= 26) {
            return \chr(64 + $position);
        }

        return (string) $position;
    }

    private function validateCalculatedPayload(ExerciseQuestionEditor $data): void
    {
        if ('' === trim(strip_tags((string) $data->calculatedText))) {
            throw new BadRequestHttpException('Please type the text.');
        }

        if ([] === $this->getCleanCalculatedVariables($data)) {
            throw new BadRequestHttpException('Please define at least one blank with the selected marker.');
        }

        $formulas = $this->getCleanCalculatedFormulas($data);
        if ([] === $formulas) {
            throw new BadRequestHttpException('Please, write the formula.');
        }

        foreach ($formulas as $formula) {
            if ('' === trim((string) $formula['formula'])) {
                throw new BadRequestHttpException('Please, write the formula.');
            }

            if ((float) $formula['score'] <= 0) {
                throw new BadRequestHttpException('Required field.');
            }
        }
    }

    private function hasCalculatedAttempts(CQuizQuestion $question): bool
    {
        if (null !== $this->entityManager->getRepository(TrackEAttempt::class)->findOneBy(['questionId' => $question->getIid()])) {
            return true;
        }
        // A learner may have opened the question without saving an answer yet.
        $id = (string) $question->getIid();

        return null !== $this->entityManager->createQueryBuilder()
            ->select('attempt.exeId')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('attempt.status = :status')
            ->andWhere('IDENTITY(attempt.quiz) IN (SELECT IDENTITY(relation.quiz) FROM '.CQuizRelQuestion::class.' relation WHERE IDENTITY(relation.question) = :questionId)')
            ->setParameter('questionId', (int) $question->getIid(), Types::INTEGER)
            ->andWhere('attempt.dataTracking = :id OR attempt.dataTracking LIKE :start OR attempt.dataTracking LIKE :middle OR attempt.dataTracking LIKE :end')
            ->setParameter('status', 'incomplete')
            ->setParameter('id', $id)
            ->setParameter('start', $id.',%')
            ->setParameter('middle', '%,'.$id.',%')
            ->setParameter('end', '%,'.$id)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * Persists the single answer row encoding "wording@@@#name:intervals::decimals;=name:formula:tolerance:type:decimals:score;...",
     * the same format read/written by the legacy exercise tool (public/main/exercise/calculated_answer.class.php).
     * Unlike the single-formula legacy format this replaces, no values are resolved here: the wording keeps its
     * [#name]/[=name] tokens, and random values are generated deterministically per student attempt at runtime.
     */
    private function persistCalculatedAnswers(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $variables = $this->getCleanCalculatedVariables($data);
        $formulas = $this->getCleanCalculatedFormulas($data);

        $encodedData = '';
        foreach ($variables as $variable) {
            $intervals = str_replace([',', ';'], ['.', '*'], (string) $variable['intervals']);
            $encodedData .= '#'.$variable['name'].':'.$intervals.'::'.$variable['decimals'].';';
        }
        foreach ($formulas as $formula) {
            $encodedData .= '='.$formula['name'].':'.$formula['formula'].':'.$formula['tolerance'].':'.$formula['toleranceType'].':'.$formula['decimals'].':'.$formula['score'].';';
        }

        $encodedAnswer = ((string) $data->calculatedText).'@@@'.$encodedData;

        $answer = new CQuizAnswer();
        $answer
            ->setQuestion($question)
            ->setAnswer($encodedAnswer)
            ->setCorrect(1)
            ->setComment((string) $data->calculatedComment)
            ->setPonderation(array_sum(array_column($formulas, 'score')))
            ->setPosition(1)
        ;
        $this->entityManager->persist($answer);
    }

    /**
     * @return array<int, array{name: string, intervals: string, decimals: int}>
     */
    private function getCleanCalculatedVariables(ExerciseQuestionEditor $data): array
    {
        $submitted = [];
        foreach ($data->calculatedVariables as $variable) {
            if (!\is_array($variable)) {
                continue;
            }

            $name = trim((string) ($variable['name'] ?? ''));
            if ('' === $name) {
                continue;
            }

            $submitted[$name] = [
                'intervals' => (string) ($variable['intervals'] ?? '1-20'),
                'decimals' => max(0, (int) ($variable['decimals'] ?? 0)),
            ];
        }

        $variables = [];
        foreach ($this->extractCalculatedTokens((string) $data->calculatedText, '#') as $name) {
            $variables[] = [
                'name' => $name,
                'intervals' => (string) ($submitted[$name]['intervals'] ?? '1-20'),
                'decimals' => (int) ($submitted[$name]['decimals'] ?? 0),
            ];
        }

        return $variables;
    }

    /**
     * @return array<int, array{name: string, formula: string, tolerance: float, toleranceType: string, decimals: int, score: float}>
     */
    private function getCleanCalculatedFormulas(ExerciseQuestionEditor $data): array
    {
        $submitted = [];
        foreach ($data->calculatedFormulas as $formula) {
            if (!\is_array($formula)) {
                continue;
            }

            $name = trim((string) ($formula['name'] ?? ''));
            if ('' === $name) {
                continue;
            }

            $submitted[$name] = $formula;
        }

        $formulas = [];
        foreach ($this->extractCalculatedTokens((string) $data->calculatedText, '=') as $name) {
            $formula = $submitted[$name] ?? [];
            $toleranceType = (string) ($formula['toleranceType'] ?? 'digit');
            $formulas[] = [
                'name' => $name,
                'formula' => trim((string) ($formula['formula'] ?? '')),
                'tolerance' => max(0.0, (float) ($formula['tolerance'] ?? 0)),
                'toleranceType' => \in_array($toleranceType, ['digit', 'percent'], true) ? $toleranceType : 'digit',
                'decimals' => max(0, (int) ($formula['decimals'] ?? 2)),
                'score' => max(0.0, (float) ($formula['score'] ?? 0)),
            ];
        }

        return $formulas;
    }

    /**
     * @return array<int, string>
     */
    private function extractCalculatedTokens(string $text, string $marker): array
    {
        preg_match_all('/\['.preg_quote($marker, '/').'([a-zA-Z0-9_]+)\]/', $text, $matches);
        $tokens = [];
        foreach ($matches[1] ?? [] as $token) {
            $token = trim((string) $token);
            if ('' !== $token && !\in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    private function addHotspotData(Operation $operation, ExerciseQuestionEditor $response, CQuiz $quiz, CQuizQuestion $question, Course $course, ?Session $session): void
    {
        if (!$this->usesHotspot((int) $question->getType())) {
            return;
        }

        $resourceNode = $question->getResourceNode();
        if (null !== $resourceNode) {
            $resourceFile = $resourceNode->getResourceFiles()->first();
            if ($resourceFile instanceof ResourceFile) {
                $response->hotspotImageName = (string) $resourceFile->getOriginalName();
                $response->hotspotImageUrl = $this->appendCourseContextToUrl(
                    $operation,
                    $this->questionRepository->getHotSpotImageUrl($question),
                    $course,
                    $session
                );
            }
        }

        $thresholds = self::HOT_SPOT_DELINEATION === (int) $question->getType()
            ? $this->getHotspotDelineationThresholds($quiz, $question)
            : [];

        $items = [];
        foreach ($this->getExistingAnswers($question) as $answer) {
            if ('noerror' === (string) $answer->getHotspotType()) {
                continue;
            }

            $position = (int) $answer->getPosition();
            $item = [
                'id' => $answer->getIid(),
                'answer' => $answer->getAnswer(),
                'comment' => (string) $answer->getComment(),
                'score' => (float) $answer->getPonderation(),
                'position' => $position,
                'hotspotType' => (string) ($answer->getHotspotType() ?: 'square'),
                'coordinates' => (string) ($answer->getHotspotCoordinates() ?: '0;0|0|0'),
            ];

            if (isset($thresholds[$position])) {
                $item += $thresholds[$position];
            }

            $items[] = $item;
        }

        $response->hotspotItems = [] !== $items ? $items : $this->getDefaultHotspotItems((int) $question->getType());
        if (self::HOT_SPOT_DELINEATION === (int) $question->getType()) {
            $this->addHotspotScenarioData($response, $quiz, $question);
        }
        $response->answers = [];
    }

    private function addHotspotScenarioData(ExerciseQuestionEditor $response, CQuiz $quiz, ?CQuizQuestion $question): void
    {
        $response->hotspotScenarioOptions = [
            ['label' => 'Select destination', 'value' => ''],
            ['label' => 'Repeat question', 'value' => 'repeat'],
            ['label' => 'End of test', 'value' => '-1'],
            ['label' => 'Other (custom URL)', 'value' => 'url'],
        ];

        foreach ($this->getScenarioQuestionOptions($quiz) as $option) {
            $response->hotspotScenarioOptions[] = $option;
        }

        if (null === $question) {
            return;
        }

        $relation = $this->getQuestionRelation($quiz, $question);
        if (!$relation instanceof CQuizRelQuestion || '' === (string) $relation->getDestination()) {
            return;
        }

        $destination = json_decode((string) $relation->getDestination(), true);
        if (!\is_array($destination)) {
            return;
        }

        $success = \is_array($destination['success'] ?? null) ? $destination['success'] : [];
        $failure = \is_array($destination['failure'] ?? null) ? $destination['failure'] : [];

        $response->hotspotScenarioSuccessType = (string) ($success['type'] ?? '');
        $response->hotspotScenarioSuccessUrl = (string) ($success['url'] ?? '');
        $response->hotspotScenarioFailureType = (string) ($failure['type'] ?? '');
        $response->hotspotScenarioFailureUrl = (string) ($failure['url'] ?? '');
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function getScenarioQuestionOptions(CQuiz $quiz): array
    {
        $relations = $this->entityManager->createQueryBuilder()
            ->select('relation', 'question')
            ->from(CQuizRelQuestion::class, 'relation')
            ->innerJoin('relation.question', 'question')
            ->andWhere('IDENTITY(relation.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->orderBy('relation.questionOrder', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $options = [];
        foreach ($relations as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (null === $question->getIid()) {
                continue;
            }

            $options[] = [
                'label' => 'Q'.(int) $relation->getQuestionOrder().': '.$this->plainText($question->getQuestion()),
                'value' => (string) $question->getIid(),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{minOverlap: int, maxExcess: int, maxMissing: int}>
     */
    private function getHotspotDelineationThresholds(CQuiz $quiz, CQuizQuestion $question): array
    {
        $relation = $this->getQuestionRelation($quiz, $question);
        if (!$relation instanceof CQuizRelQuestion || '' === (string) $relation->getDestination()) {
            return [];
        }

        $destination = json_decode((string) $relation->getDestination(), true);
        if (!\is_array($destination)) {
            return [];
        }

        $thresholds = \is_array($destination['thresholds'] ?? null) ? $destination['thresholds'] : [];
        $result = [];
        foreach ($thresholds as $position => $values) {
            if (!\is_array($values)) {
                continue;
            }

            $result[(int) $position] = [
                'minOverlap' => $this->normalizePercentage($values['minOverlap'] ?? 1, 1),
                'maxExcess' => $this->normalizePercentage($values['maxExcess'] ?? 100, 100),
                'maxMissing' => $this->normalizePercentage($values['maxMissing'] ?? 100, 100),
            ];
        }

        return $result;
    }

    private function getQuestionRelation(CQuiz $quiz, CQuizQuestion $question): ?CQuizRelQuestion
    {
        $relation = $this->entityManager->getRepository(CQuizRelQuestion::class)->findOneBy([
            'quiz' => $quiz,
            'question' => $question,
        ]);

        return $relation instanceof CQuizRelQuestion ? $relation : null;
    }

    private function applyAdaptiveQuestionDestination(CQuizRelQuestion $relation, ExerciseQuestionEditor $data): void
    {
        $type = (int) $data->type;
        if (!$this->isAdaptiveScenarioQuestionType($type) || !$this->isHotspotDelineationQuestionAllowed($relation->getQuiz())) {
            $relation->setDestination(null);

            return;
        }

        $destinationData = [
            'success' => [
                'type' => $this->normalizeScenarioDestinationType($data->hotspotScenarioSuccessType),
                'url' => trim($data->hotspotScenarioSuccessUrl),
            ],
            'failure' => [
                'type' => $this->normalizeScenarioDestinationType($data->hotspotScenarioFailureType),
                'url' => trim($data->hotspotScenarioFailureUrl),
            ],
        ];

        if (self::HOT_SPOT_DELINEATION === $type) {
            $thresholds = [];
            foreach ($this->getCleanHotspotItems($data) as $item) {
                if ('delineation' !== (string) ($item['hotspotType'] ?? '')) {
                    continue;
                }

                $thresholds[(string) (int) ($item['position'] ?? 1)] = [
                    'minOverlap' => (int) ($item['minOverlap'] ?? 1),
                    'maxExcess' => (int) ($item['maxExcess'] ?? 100),
                    'maxMissing' => (int) ($item['maxMissing'] ?? 100),
                ];
            }
            $destinationData['thresholds'] = $thresholds;
        }

        $destination = json_encode($destinationData);

        $relation->setDestination(false === $destination ? null : $destination);
    }

    private function normalizePercentage(mixed $value, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return min(100, max(0, (int) $value));
    }

    private function normalizeScenarioDestinationType(string $value): string
    {
        $value = trim($value);
        if ('' === $value || 'repeat' === $value || '-1' === $value || 'url' === $value || ctype_digit($value)) {
            return $value;
        }

        return '';
    }

    private function plainText(string $value): string
    {
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCleanHotspotItems(ExerciseQuestionEditor $data): array
    {
        $items = [];
        foreach ($data->hotspotItems as $index => $item) {
            if (!\is_array($item)) {
                continue;
            }

            $hotspotType = $this->normalizeHotspotType((string) ($item['hotspotType'] ?? 'square'));
            $answer = trim((string) ($item['answer'] ?? ''));
            if ('delineation' === $hotspotType && '' === $answer) {
                $answer = 'delineation';
            }
            if ('oar' === $hotspotType && '' === $answer) {
                $answer = 'Area to avoid';
            }

            $coordinates = $this->normalizeHotspotCoordinates((string) ($item['coordinates'] ?? ''));
            if ('' === $answer || '' === $coordinates) {
                continue;
            }

            $items[] = [
                'answer' => $answer,
                'comment' => (string) ($item['comment'] ?? ''),
                'score' => 'oar' === $hotspotType ? 0.0 : max(0.0, (float) ($item['score'] ?? 0.0)),
                'position' => $index + 1,
                'hotspotType' => $hotspotType,
                'coordinates' => $coordinates,
                'minOverlap' => $this->normalizePercentage($item['minOverlap'] ?? 1, 1),
                'maxExcess' => $this->normalizePercentage($item['maxExcess'] ?? 100, 100),
                'maxMissing' => $this->normalizePercentage($item['maxMissing'] ?? 100, 100),
            ];
        }

        return $items;
    }

    private function validateHotspotPayload(ExerciseQuestionEditor $data): void
    {
        $items = $this->getCleanHotspotItems($data);
        if (0 === \count($items)) {
            throw new BadRequestHttpException('Please draw at least one hotspot.');
        }

        if (self::HOT_SPOT_COMBINATION === (int) $data->type) {
            if ((float) $data->globalScore <= 0) {
                throw new BadRequestHttpException('Required field.');
            }

            return;
        }

        if (self::HOT_SPOT_DELINEATION === (int) $data->type) {
            $hasDelineation = false;
            foreach ($items as $item) {
                if ('delineation' === (string) ($item['hotspotType'] ?? '')) {
                    $hasDelineation = true;
                }

                if ('oar' !== (string) ($item['hotspotType'] ?? '') && (float) ($item['score'] ?? 0.0) <= 0) {
                    throw new BadRequestHttpException('You must give a positive score for each hotspots');
                }
            }

            if (!$hasDelineation) {
                throw new BadRequestHttpException('Please draw at least one delineation.');
            }

            return;
        }

        foreach ($items as $item) {
            if ((float) ($item['score'] ?? 0.0) <= 0) {
                throw new BadRequestHttpException('You must give a positive score for each hotspots');
            }
        }
    }

    private function persistHotspotAnswers(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $position = 1;
        foreach ($this->getCleanHotspotItems($data) as $item) {
            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer((string) $item['answer'])
                ->setCorrect(0)
                ->setComment((string) $item['comment'])
                ->setPonderation(self::HOT_SPOT_COMBINATION === (int) $data->type ? 0.0 : (float) $item['score'])
                ->setPosition($position)
                ->setHotspotCoordinates((string) $item['coordinates'])
                ->setHotspotType((string) $item['hotspotType'])
            ;
            $this->entityManager->persist($answer);
            ++$position;
        }

        if (self::HOT_SPOT_DELINEATION === (int) $data->type) {
            $answer = new CQuizAnswer();
            $answer
                ->setQuestion($question)
                ->setAnswer('noerror')
                ->setCorrect(0)
                ->setComment('')
                ->setPonderation(0.0)
                ->setPosition($position)
                ->setHotspotCoordinates(null)
                ->setHotspotType('noerror')
            ;
            $this->entityManager->persist($answer);
        }
    }

    private function normalizeHotspotType(string $type): string
    {
        return \in_array($type, ['square', 'circle', 'poly', 'delineation', 'oar'], true) ? $type : 'square';
    }

    private function normalizeHotspotCoordinates(string $coordinates): string
    {
        $coordinates = trim($coordinates);
        if ('' === $coordinates || '0;0|0|0' === $coordinates) {
            return '';
        }

        return $coordinates;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getDefaultHotspotItems(int $type): array
    {
        if (self::HOT_SPOT_DELINEATION === $type) {
            return [
                [
                    'id' => null,
                    'answer' => 'delineation',
                    'comment' => '',
                    'score' => 10.0,
                    'position' => 1,
                    'hotspotType' => 'delineation',
                    'coordinates' => '0;0|0|0',
                ],
            ];
        }

        return [
            [
                'id' => null,
                'answer' => '',
                'comment' => '',
                'score' => self::HOT_SPOT_COMBINATION === $type ? 0.0 : 10.0,
                'position' => 1,
                'hotspotType' => 'square',
                'coordinates' => '0;0|0|0',
            ],
        ];
    }

    private function usesHotspot(int $type): bool
    {
        return \in_array($type, [self::HOT_SPOT, self::HOT_SPOT_DELINEATION, self::HOT_SPOT_COMBINATION], true);
    }

    private function addAnnotationData(Operation $operation, ExerciseQuestionEditor $response, CQuizQuestion $question, Course $course, ?Session $session): void
    {
        if (self::ANNOTATION !== (int) $question->getType()) {
            return;
        }

        $resourceNode = $question->getResourceNode();
        if (null === $resourceNode) {
            return;
        }

        $resourceFile = $resourceNode->getResourceFiles()->first();
        if (!$resourceFile instanceof ResourceFile) {
            return;
        }

        $response->annotationImageName = (string) $resourceFile->getOriginalName();
        $response->annotationImageUrl = $this->appendCourseContextToUrl(
            $operation,
            $this->questionRepository->getHotSpotImageUrl($question),
            $course,
            $session
        );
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

    private function addCalculatedData(ExerciseQuestionEditor $response, CQuizQuestion $question): void
    {
        if (self::CALCULATED_ANSWER !== (int) $question->getType()) {
            return;
        }

        $answers = $this->getExistingAnswers($question);
        $firstAnswer = $answers[0] ?? null;
        if (!$firstAnswer instanceof CQuizAnswer) {
            $response->calculatedText = $this->getDefaultCalculatedText();
            $response->calculatedVariables = [];
            $response->calculatedFormulas = [];
            $response->calculatedComment = '';
            $response->answers = [];

            return;
        }

        $parsed = $this->parseCalculatedAnswer((string) $firstAnswer->getAnswer());
        $response->calculatedText = $parsed['text'];
        $response->calculatedVariables = array_values($parsed['variables']);
        $response->calculatedFormulas = array_values($parsed['formulas']);
        $response->calculatedComment = (string) $firstAnswer->getComment();
        $response->score = (float) $question->getPonderation();
        $response->answers = [];
    }

    /**
     * @return array{
     *     text: string,
     *     variables: array<string, array{name: string, intervals: string, decimals: int}>,
     *     formulas: array<string, array{name: string, formula: string, tolerance: float, toleranceType: string, decimals: int, score: float}>
     * }
     */
    private function parseCalculatedAnswer(string $encodedAnswer): array
    {
        $parts = explode('@@@', $encodedAnswer, 2);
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
                    'intervals' => str_replace('*', '; ', $intervals),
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

    private function getDefaultCalculatedText(): string
    {
        return '<p>[#a] + [#b] = [=result]</p>';
    }

    private function validateFillBlanksPayload(ExerciseQuestionEditor $data): void
    {
        $type = (int) $data->type;
        $text = trim((string) $data->fillBlanksText);
        if ('' === trim(strip_tags($text))) {
            throw new BadRequestHttpException('The fill in blanks text is required.');
        }

        $blanks = $this->extractFillBlankAnswers($text, (int) $data->fillBlanksSeparator);
        if (0 === \count($blanks)) {
            throw new BadRequestHttpException('Please define at least one blank with the selected marker.');
        }

        if (self::FILL_IN_BLANKS_COMBINATION === $type) {
            if ((float) $data->globalScore <= 0) {
                throw new BadRequestHttpException('Required field.');
            }

            return;
        }

        if ($this->calculateFillBlanksScore($data) <= 0) {
            throw new BadRequestHttpException('Required field.');
        }
    }

    private function persistFillBlanksAnswer(CQuizQuestion $question, ExerciseQuestionEditor $data): void
    {
        $answer = new CQuizAnswer();
        $answer
            ->setQuestion($question)
            ->setAnswer($this->buildFillBlanksAnswerString($data))
            ->setCorrect(0)
            ->setComment((string) $data->fillBlanksComment)
            ->setPonderation($this->calculateQuestionScore($data))
            ->setPosition(1)
        ;
        $this->entityManager->persist($answer);
    }

    private function buildFillBlanksAnswerString(ExerciseQuestionEditor $data): string
    {
        $separator = $this->normalizeFillBlanksSeparator((int) $data->fillBlanksSeparator);
        $text = $this->normalizeFillBlanksText((string) $data->fillBlanksText, $separator);
        $blanks = $this->extractFillBlankAnswers($text, $separator);
        $items = \is_array($data->fillBlankItems) ? array_values($data->fillBlankItems) : [];

        $weights = [];
        $sizes = [];
        foreach ($blanks as $index => $_blank) {
            $item = $items[$index] ?? [];
            $weights[] = self::FILL_IN_BLANKS_COMBINATION === (int) $data->type
                ? 0.0
                : max(0.0, (float) ($item['score'] ?? 1.0));
            $sizes[] = $this->normalizeFillBlanksInputSize((int) ($item['inputSize'] ?? 200));
        }

        return \sprintf(
            '%s::%s:%s:%d@%s',
            $text,
            implode(',', $weights),
            implode(',', $sizes),
            $separator,
            $data->fillBlanksSwitchable ? '1' : ''
        );
    }

    private function normalizeFillBlanksText(string $text, int $separator): string
    {
        [$start, $end] = $this->getFillBlankSeparators($separator);
        $pattern = '/'.preg_quote($start, '/').'(.*?)'.preg_quote($end, '/').'/s';

        return preg_replace_callback(
            $pattern,
            static fn (array $matches): string => $start.trim((string) $matches[1]).$end,
            $text
        ) ?? $text;
    }

    private function calculateFillBlanksScore(ExerciseQuestionEditor $data): float
    {
        $score = 0.0;
        foreach ($this->normalizeFillBlankItems($data) as $item) {
            $score += max(0.0, (float) ($item['score'] ?? 0.0));
        }

        return $score;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeFillBlankItems(ExerciseQuestionEditor $data): array
    {
        $text = (string) $data->fillBlanksText;
        $separator = $this->normalizeFillBlanksSeparator((int) $data->fillBlanksSeparator);
        $blanks = $this->extractFillBlankAnswers($text, $separator);
        $submittedItems = \is_array($data->fillBlankItems) ? array_values($data->fillBlankItems) : [];
        $items = [];

        foreach ($blanks as $index => $blank) {
            $submitted = $submittedItems[$index] ?? [];
            $items[] = [
                'answer' => $blank,
                'score' => max(0.0, (float) ($submitted['score'] ?? 1.0)),
                'inputSize' => $this->normalizeFillBlanksInputSize((int) ($submitted['inputSize'] ?? 200)),
                'position' => $index + 1,
            ];
        }

        return $items;
    }

    /**
     * @return array<int, string>
     */
    private function extractFillBlankAnswers(string $text, int $separator): array
    {
        [$start, $end] = $this->getFillBlankSeparators($this->normalizeFillBlanksSeparator($separator));
        $pattern = '/'.preg_quote($start, '/').'(.*?)'.preg_quote($end, '/').'/s';
        preg_match_all($pattern, $text, $matches);

        return array_map(
            static fn (string $value): string => trim($value),
            $matches[1] ?? []
        );
    }

    private function normalizeFillBlanksSeparator(int $separator): int
    {
        return \in_array($separator, [0, 1, 2, 3, 4, 5, 6], true) ? $separator : 0;
    }

    private function normalizeFillBlanksInputSize(int $inputSize): int
    {
        if ($inputSize < 40) {
            return 40;
        }

        if ($inputSize > 800) {
            return 800;
        }

        return $inputSize;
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

    private function addFillBlanksData(ExerciseQuestionEditor $response, CQuizQuestion $question): void
    {
        $type = (int) $question->getType();
        if (!$this->usesFillBlanks($type)) {
            return;
        }

        $answer = $this->getFirstAnswer($question);
        $parsed = $this->parseFillBlanksAnswer($answer?->getAnswer() ?? '');

        $response->fillBlanksText = $parsed['text'];
        $response->fillBlankItems = $this->buildFillBlankItems(
            $parsed['text'],
            $parsed['weights'],
            $parsed['sizes'],
            $parsed['separator']
        );
        $response->fillBlanksSeparator = $parsed['separator'];
        $response->fillBlanksSwitchable = $parsed['switchable'];
        $response->fillBlanksCaseInsensitive = 'case:false' === (string) $question->getExtra();
        $response->fillBlanksComment = (string) ($answer?->getComment() ?? '');
        if (self::FILL_IN_BLANKS_COMBINATION === $type) {
            $response->globalScore = (float) $question->getPonderation();
            $response->score = 0.0;
        } else {
            $response->score = (float) $question->getPonderation();
        }
    }

    private function getFirstAnswer(CQuizQuestion $question): ?CQuizAnswer
    {
        $answer = $this->entityManager->createQueryBuilder()
            ->select('answer')
            ->from(CQuizAnswer::class, 'answer')
            ->andWhere('IDENTITY(answer.question) = :questionId')
            ->setParameter('questionId', (int) $question->getIid(), Types::INTEGER)
            ->orderBy('answer.position', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $answer instanceof CQuizAnswer ? $answer : null;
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
            $separator = $this->normalizeFillBlanksSeparator((int) ($details[2] ?? 0));
        } else {
            foreach ($weights as $_weight) {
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
     * @return array<int, array{answer: string, score: float, inputSize: int, position: int}>
     */
    private function buildFillBlankItems(string $text, array $weights, array $sizes, int $separator): array
    {
        $blanks = $this->extractFillBlankAnswers($text, $separator);
        $items = [];
        foreach ($blanks as $index => $blank) {
            $items[] = [
                'answer' => $blank,
                'score' => (float) ($weights[$index] ?? 1.0),
                'inputSize' => (int) ($sizes[$index] ?? 200),
                'position' => $index + 1,
            ];
        }

        return $items;
    }

    /**
     * @return array<int, float>
     */
    private function parseFloatList(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_map(
            static fn (string $item): float => (float) trim($item),
            explode(',', $value)
        );
    }

    /**
     * @return array<int, int>
     */
    private function parseIntegerList(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_map(
            static fn (string $item): int => max(40, (int) trim($item)),
            explode(',', $value)
        );
    }

    private function addDraggableData(ExerciseQuestionEditor $response, CQuizQuestion $question): void
    {
        if (!$this->usesDraggableOrdering((int) $question->getType())) {
            return;
        }

        $response->draggableItems = $this->buildDraggableItems($question);
        $response->matchingOrientation = \in_array((string) $question->getExtra(), ['h', 'v'], true) ? (string) $question->getExtra() : 'h';
        $response->answers = [];
        $response->score = (float) $question->getPonderation();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildDraggableItems(CQuizQuestion $question): array
    {
        $items = [];
        foreach ($this->getExistingAnswers($question) as $answer) {
            $correct = (int) ($answer->getCorrect() ?? 0);
            if ($correct <= 0) {
                continue;
            }

            $items[] = [
                'id' => (int) $answer->getIid(),
                'localId' => 'draggable-'.(int) $answer->getPosition(),
                'answer' => $answer->getAnswer(),
                'targetPosition' => $correct,
                'comment' => (string) $answer->getComment(),
                'score' => (float) $answer->getPonderation(),
                'position' => \count($items) + 1,
            ];
        }

        if ([] === $items) {
            return [
                ['id' => null, 'localId' => 'draggable-1', 'answer' => '', 'targetPosition' => 1, 'comment' => '', 'score' => 10.0, 'position' => 1],
                ['id' => null, 'localId' => 'draggable-2', 'answer' => '', 'targetPosition' => 2, 'comment' => '', 'score' => 10.0, 'position' => 2],
            ];
        }

        return $items;
    }

    private function usesDraggableOrdering(int $type): bool
    {
        return self::DRAGGABLE === $type;
    }

    private function isStructuralQuestionType(int $type): bool
    {
        return \in_array($type, [self::MEDIA_QUESTION, self::PAGE_BREAK], true);
    }

    private function usesMatching(int $type): bool
    {
        return \in_array($type, [self::MATCHING, self::MATCHING_COMBINATION, self::MATCHING_DRAGGABLE, self::MATCHING_DRAGGABLE_COMBINATION], true);
    }

    private function usesFillBlanks(int $type): bool
    {
        return \in_array($type, [self::FILL_IN_BLANKS, self::FILL_IN_BLANKS_COMBINATION], true);
    }

    private function buildDropdownListText(CQuizQuestion $question): string
    {
        $type = (int) $question->getType();
        if (!\in_array($type, [self::MULTIPLE_ANSWER_DROPDOWN, self::MULTIPLE_ANSWER_DROPDOWN_COMBINATION], true)) {
            return '';
        }

        $lines = [];
        foreach ($this->getExistingAnswers($question) as $answer) {
            $lines[] = trim(strip_tags(html_entity_decode((string) $answer->getAnswer(), ENT_QUOTES, 'UTF-8')));
        }

        return implode(PHP_EOL, array_values(array_filter($lines, static fn (string $line): bool => '' !== $line)));
    }

    private function buildGlobalResponse(Operation $operation, CQuizQuestion $question, Course $course, ?Session $session): ExerciseQuestionEditor
    {
        $response = new ExerciseQuestionEditor();
        $response->exerciseId = 0;
        $response->questionId = (int) $question->getIid();
        $response->type = (int) $question->getType();
        $response->typeLabel = $this->getQuestionTypeLabel((int) $question->getType());
        $response->title = $question->getQuestion();
        $response->description = (string) $question->getDescription();
        $response->feedback = (string) $question->getFeedback();
        $response->dropdownListText = $this->buildDropdownListText($question);
        $response->score = (float) $question->getPonderation();
        $response->globalScore = $this->usesGlobalScore((int) $question->getType()) ? (float) $question->getPonderation() : 0.0;
        [$response->correctScore, $response->wrongScore, $response->unknownScore] = $this->getTrueFalseScores($question);
        $response->usesGlobalScore = $this->usesGlobalScore((int) $question->getType());
        $response->hasFixedUnknownAnswer = self::UNIQUE_ANSWER_NO_OPTION === (int) $question->getType();
        $response->mandatory = false;
        $response->duration = $question->getDuration();
        $response->difficulty = max(1, (int) $question->getLevel());
        $response->categoryId = $this->getFirstCategoryId($question);
        $response->parentMediaId = 0;
        $response->answers = $this->getResponseAnswers($question);
        SimpleTrueFalseQuestion::prepareResponse($response, $question);
        $this->addAnnotationData($operation, $response, $question, $course, $session);
        $this->addCalculatedData($response, $question);
        $this->addFillBlanksData($response, $question);
        $this->addMatchingData($response, $question);
        SelectWordsQuestion::prepareResponse($response, $question);
        $this->addDraggableData($response, $question);
        $response->noNegativeScore = self::GLOBAL_MULTIPLE_ANSWER === (int) $question->getType() && $this->hasNoNegativeScore($response->answers);
        $response->questionCount = 0;
        $response->totalScore = 0.0;
        $response->categoryOptions = $this->getCategoryOptions($course, $session);
        $response->mediaOptions = [];
        $response->legacyUrls = [];
        $response->allowQuestionFeedback = $this->isQuestionFeedbackEnabled();
        $response->imageZoomEnabled = $this->isImageZoomEnabled();
        $response->allowMandatoryQuestion = false;

        return $response;
    }

    private function buildResponse(Operation $operation, CQuiz $quiz, CQuizQuestion $question, Course $course, ?Session $session): ExerciseQuestionEditor
    {
        $response = new ExerciseQuestionEditor();
        $response->exerciseId = (int) $quiz->getIid();
        $response->questionId = (int) $question->getIid();
        $response->type = (int) $question->getType();
        $response->typeLabel = $this->getQuestionTypeLabel((int) $question->getType());
        $response->title = $question->getQuestion();
        $response->description = (string) $question->getDescription();
        $response->feedback = (string) $question->getFeedback();
        $response->dropdownListText = $this->buildDropdownListText($question);
        $response->score = (float) $question->getPonderation();
        $response->globalScore = $this->usesGlobalScore((int) $question->getType()) ? (float) $question->getPonderation() : 0.0;
        [$response->correctScore, $response->wrongScore, $response->unknownScore] = $this->getTrueFalseScores($question);
        $response->usesGlobalScore = $this->usesGlobalScore((int) $question->getType());
        $response->hasFixedUnknownAnswer = self::UNIQUE_ANSWER_NO_OPTION === (int) $question->getType();
        $response->mandatory = $this->isQuestionMandatoryInCategory($question);
        $response->duration = $question->getDuration();
        $response->difficulty = max(1, (int) $question->getLevel());
        $response->categoryId = $this->getFirstCategoryId($question);
        $response->parentMediaId = (int) ($question->getParentMediaId() ?? 0);
        $response->answers = $this->getResponseAnswers($question);
        SimpleTrueFalseQuestion::prepareResponse($response, $question);
        $this->addAnnotationData($operation, $response, $question, $course, $session);
        $this->addHotspotData($operation, $response, $quiz, $question, $course, $session);
        $this->addCalculatedData($response, $question);
        $this->addFillBlanksData($response, $question);
        $this->addMatchingData($response, $question);
        SelectWordsQuestion::prepareResponse($response, $question);
        $this->addDraggableData($response, $question);
        $response->noNegativeScore = self::GLOBAL_MULTIPLE_ANSWER === (int) $question->getType() && $this->hasNoNegativeScore($response->answers);
        $summary = $this->getQuestionSummary($quiz);
        $response->questionCount = (int) $summary['questionCount'];
        $response->totalScore = (float) $summary['totalScore'];
        $response->legacyUrls = [
            'questions' => '/main/exercise/admin.php?'.http_build_query([
                'exerciseId' => (int) $quiz->getIid(),
                'cid' => (int) $course->getId(),
                'sid' => (int) ($session?->getId() ?? 0),
            ]),
        ];
        $response->allowQuestionFeedback = $this->isQuestionFeedbackEnabled();
        $response->allowMandatoryQuestion = $this->isMandatoryQuestionInCategoryEnabled($quiz);

        return $response;
    }

    private function applyActiveLinkConstraints(QueryBuilder $queryBuilder, string $alias, ?Session $session, bool $includeCourseWhenSessionSelected): void
    {
        $queryBuilder
            ->andWhere($alias.'.deletedAt IS NULL')
            ->andWhere($alias.'.endVisibilityAt IS NULL')
            ->andWhere($alias.'.visibility IN (0,2)')
        ;

        $this->applySessionFilter($queryBuilder, $alias, $session, $includeCourseWhenSessionSelected);
    }

    private function applySessionFilter(QueryBuilder $queryBuilder, string $alias, ?Session $session, bool $includeCourseWhenSessionSelected = false): void
    {
        if (null !== $session) {
            if ($includeCourseWhenSessionSelected) {
                $queryBuilder->andWhere('(IDENTITY('.$alias.'.session) = :sessionId OR '.$alias.'.session IS NULL)');

                return;
            }

            $queryBuilder->andWhere('IDENTITY('.$alias.'.session) = :sessionId');

            return;
        }

        $queryBuilder->andWhere($alias.'.session IS NULL');
    }

    private function isQuestionMandatoryInCategory(CQuizQuestion $question): bool
    {
        $questionId = (int) ($question->getIid() ?? 0);
        if ($questionId <= 0 || !$this->hasMandatoryQuestionCategoryColumn()) {
            return 1 === (int) $question->getMandatory();
        }

        $value = $this->entityManager->getConnection()->fetchOne(
            'SELECT mandatory FROM c_quiz_question_rel_category WHERE question_id = :questionId ORDER BY iid ASC LIMIT 1',
            ['questionId' => $questionId],
            ['questionId' => Types::INTEGER]
        );

        if (false === $value) {
            return 1 === (int) $question->getMandatory();
        }

        return 1 === (int) $value;
    }
}
