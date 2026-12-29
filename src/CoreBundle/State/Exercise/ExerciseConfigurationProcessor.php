<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseConfiguration;
use Chamilo\CoreBundle\Component\Exercise\FinalExamAccessRule;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelItem;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\FinalExamAccessRuleConfigurationHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\ResourceDefaultVisibilityHelper;
use Chamilo\CoreBundle\Helpers\SessionContentWriteHelper;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * @implements ProcessorInterface<ExerciseConfiguration, ExerciseConfiguration>
 */
final readonly class ExerciseConfigurationProcessor implements ProcessorInterface
{
    private const FEEDBACK_TYPE_DIRECT = 1;
    private const FEEDBACK_TYPE_EXAM = 2;
    private const FEEDBACK_TYPE_POPUP = 3;
    private const FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE = 4;
    private const QUESTION_SELECTION_RANDOM = 2;
    private const STATUS_INCOMPLETE = 'incomplete';
    private const MEDIA_QUESTION = 15;
    private const PAGE_BREAK = 31;
    private const SKILL_ITEM_TYPE_EXERCISE = 1;

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private GradebookLinkManager $gradebookLinkManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private ResourceDefaultVisibilityHelper $resourceDefaultVisibilityHelper,
        private FinalExamAccessRuleConfigurationHelper $finalExamAccessRuleConfigurationHelper,
        private SessionContentWriteHelper $sessionContentWriteHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ExerciseConfiguration
    {
        if (!$data instanceof ExerciseConfiguration) {
            throw new BadRequestHttpException('Invalid exercise configuration payload.');
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        if (!$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('You are not allowed to manage exercises in this context.');
        }
        $this->getLanguageFromCode($data->language);

        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : (int) ($data->exerciseId ?? 0);
        $finalExamAccessRuleEnabled = $this->isSettingEnabled(FinalExamAccessRule::SETTING);
        if ($finalExamAccessRuleEnabled) {
            $this->finalExamAccessRuleConfigurationHelper->assertValid(
                $exerciseId > 0 ? $this->quizRepository->findInCourseContext($exerciseId, $course, $session) : null,
                $data->finalExamAccessRule,
            );
        }

        if ($exerciseId > 0) {
            $quiz = $this->updateExercise($exerciseId, $data, $course, $session);
        } else {
            $quiz = $this->createExercise($data, $course, $session);
        }

        $this->entityManager->flush();
        $this->applyResourceLanguage($quiz, $data->language);
        $this->updateLearningPathTitles($quiz, $data);
        $this->saveCategoryMatrix($quiz, $data);
        $this->saveExerciseSkills($quiz, $data, $course, $session);
        $this->saveExerciseExtraFields($quiz, $data);
        // The form only shows the access conditions while the platform allows them
        if ($finalExamAccessRuleEnabled) {
            $this->finalExamAccessRuleConfigurationHelper->save($quiz, $data->finalExamAccessRule);
        }
        $this->saveExerciseGradebookLink($quiz, $data, $course, $session);
        if ($exerciseId > 0) {
            $this->deleteCurrentEditorIncompleteAttempts($quiz, $course, $session);
        }
        $this->entityManager->flush();

        return $this->buildResponse($quiz, $course, $session);
    }

    /**
     * Legacy exercise/admin.php removes incomplete attempts for the current editor
     * when exercise settings are edited. Keep the same behavior here so a stale
     * data_tracking list cannot override a newly saved question/category selection.
     */
    private function deleteCurrentEditorIncompleteAttempts(CQuiz $quiz, Course $course, ?Session $session): void
    {
        $user = $this->security->getUser();
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if (!$user instanceof User || $exerciseId <= 0) {
            return;
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('attempt')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('IDENTITY(attempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(attempt.course) = :courseId')
            ->andWhere('IDENTITY(attempt.user) = :userId')
            ->andWhere('attempt.status = :status')
            ->setParameter('exerciseId', $exerciseId, Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $user->getId(), Types::INTEGER)
            ->setParameter('status', self::STATUS_INCOMPLETE)
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(attempt.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('attempt.session IS NULL');
        }

        foreach ($queryBuilder->getQuery()->getResult() as $attempt) {
            if ($attempt instanceof TrackEExercise) {
                $this->entityManager->remove($attempt);
            }
        }
    }

    private function createExercise(ExerciseConfiguration $data, Course $course, ?Session $session): CQuiz
    {
        $this->validatePayload($data);

        $quiz = new CQuiz();
        $this->applyCommonFields($quiz, $data, $course);
        $quiz
            ->setParent($course)
            ->addCourseLink(
                $course,
                $session,
                visibility: $this->resourceDefaultVisibilityHelper->getResourceLinkVisibility(ResourceDefaultVisibilityHelper::EXERCISE, $course),
            )
        ;

        $this->quizRepository->create($quiz);

        return $quiz;
    }

    private function updateExercise(int $exerciseId, ExerciseConfiguration $data, Course $course, ?Session $session): CQuiz
    {
        $quiz = $this->quizRepository->findInCourseContext($exerciseId, $course, $session)
        ?? throw new NotFoundHttpException('The requested exercise was not found.');
        if (!$this->sessionContentWriteHelper->canModify($quiz, $course, $session)) {
            throw new AccessDeniedHttpException('This exercise belongs to the base course and cannot be changed from a session.');
        }
        $this->validatePayload($data);
        $this->applyCommonFields($quiz, $data, $course);
        $this->entityManager->persist($quiz);

        return $quiz;
    }

    private function applyCommonFields(CQuiz $quiz, ExerciseConfiguration $data, Course $course): void
    {
        $startTime = $this->parseOptionalDate($data->startTime, 'startTime');
        $endTime = $this->parseOptionalDate($data->endTime, 'endTime');

        if (null !== $startTime && null !== $endTime && $startTime > $endTime) {
            throw new BadRequestHttpException('The first date should be before the end date.');
        }

        $feedbackType = $this->normalizeFeedbackType($data->feedbackType);
        if (
            \in_array($feedbackType, [self::FEEDBACK_TYPE_DIRECT, self::FEEDBACK_TYPE_POPUP], true)
            && !$this->isSettingEnabled('enable_quiz_scenario')
        ) {
            $feedbackType = $feedbackType === (int) $quiz->getFeedbackType() ? (int) $quiz->getFeedbackType() : 0;
        }

        if (self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE === $feedbackType && !$this->isProgressiveAdaptiveSettingEnabled()) {
            $feedbackType = self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE === $quiz->getFeedbackType() ? $quiz->getFeedbackType() : 0;
        }

        $resultsDisabled = $this->normalizeResultsDisabled($data->resultsDisabled);
        if ($this->isImmediateFeedbackType($feedbackType)) {
            $resultsDisabled = 0;
        }

        $type = $data->type;
        if (!\in_array($type, [CQuiz::ALL_ON_ONE_PAGE, CQuiz::ONE_PER_PAGE], true)) {
            $type = CQuiz::ONE_PER_PAGE;
        }

        if ($this->isImmediateFeedbackType($feedbackType)) {
            $type = CQuiz::ONE_PER_PAGE;
        }

        $questionSelectionType = $this->normalizeQuestionSelectionType($data->questionSelectionType);
        $random = 0;
        $randomByCategory = 0;
        if (self::QUESTION_SELECTION_RANDOM === $questionSelectionType) {
            $random = $this->normalizeRandomQuestionCount($data->random);
            if (0 !== $random) {
                $randomByCategory = $this->normalizeRandomByCategory($data->randomByCategory);
            }
        }
        $maxAttempt = max(0, $data->maxAttempt);
        $propagateNeg = $data->propagateNeg ? 1 : 0;
        $reviewAnswers = $data->reviewAnswers ? 1 : 0;
        $expiredTime = max(0, $data->expiredTime);

        $quiz
            ->setTitle(trim($data->title))
            ->setDescription((string) $data->description)
            ->setType($type)
            ->setStartTime($startTime)
            ->setEndTime($endTime)
            ->setDuration($this->normalizeNullablePositiveInteger($data->duration))
            ->setMaxAttempt($maxAttempt)
            ->setPassPercentage(max(0, min(100, $data->passPercentage)))
            ->setRandom($random)
            ->setRandomByCategory($randomByCategory)
            ->setRandomAnswers($data->randomAnswers)
            ->setShowPreviousButton($data->showPreviousButton)
            ->setPreventBackwards($data->preventBackwards ? 1 : 0)
            ->setHideAttemptsTable($data->hideAttemptsTable)
            ->setAllowQuestionFeedbackReports($data->allowQuestionFeedbackReports)
            ->setAutoLaunch($data->autoLaunch)
            ->setNotifications($this->normalizeNotifications($data->notifications))
            ->setAccessCondition((string) $data->accessCondition)
            ->setSound((string) $data->sound)
            ->setFeedbackType($feedbackType)
            ->setResultsDisabled($resultsDisabled)
            ->setQuestionSelectionType($questionSelectionType)
            ->setDisplayCategoryName($data->displayCategoryName ? 1 : 0)
            ->setHideQuestionTitle($data->hideQuestionTitle)
            ->setHideQuestionType($data->hideQuestionType)
            ->setShowQuestionMaxScore($data->showQuestionMaxScore)
            ->setHideQuestionNumber($data->hideQuestionNumber ? 1 : 0)
            ->setPropagateNeg($propagateNeg)
            ->setSaveCorrectAnswers(max(0, $data->saveCorrectAnswers))
            ->setReviewAnswers($reviewAnswers)
            ->setExpiredTime($expiredTime)
            ->setDisplayChartDegreeCertainty($this->normalizeBinaryInteger($data->displayChartDegreeCertainty))
            ->setSendEmailChartDegreeCertainty($this->normalizeBinaryInteger($data->sendEmailChartDegreeCertainty))
            ->setNotDisplayBalancePercentageCategorieQuestion($this->normalizeBinaryInteger($data->notDisplayBalancePercentageCategorieQuestion))
            ->setDisplayChartDegreeCertaintyCategory($this->normalizeBinaryInteger($data->displayChartDegreeCertaintyCategory))
            ->setGatherQuestionsCategories($this->normalizeBinaryInteger($data->gatherQuestionsCategories))
            ->setTextWhenFinished((string) $data->textWhenFinished)
            ->setTextWhenFinishedFailure((string) $data->textWhenFinishedFailure)
        ;

        if ($this->isSettingEnabled('exercise.allow_quiz_results_page_config')) {
            $quiz->setPageResultConfiguration($this->normalizePageResultConfigurationForStorage($data->pageResultConfiguration));
        }

        $category = $this->getCategory($data->categoryId, $course);
        if ($category instanceof CQuizCategory) {
            $quiz->setQuizCategory($category);
        }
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
     * Stores the same keys as legacy Exercise::setPageResultConfiguration().
     *
     * @param array<string, mixed> $configuration
     *
     * @return array<string, string>
     */
    private function normalizePageResultConfigurationForStorage(array $configuration): array
    {
        return [
            'hide_expected_answer' => $this->isEnabledPageResultFlag($configuration, 'hideExpectedAnswers', 'hide_expected_answer') ? 'on' : '',
            'hide_question_score' => $this->isEnabledPageResultFlag($configuration, 'hideQuestionScore', 'hide_question_score') ? 'on' : '',
            'hide_total_score' => $this->isEnabledPageResultFlag($configuration, 'hideTotalScore', 'hide_total_score') ? 'on' : '',
            'hide_category_table' => $this->isEnabledPageResultFlag($configuration, 'hideCategoryTable', 'hide_category_table') ? 'on' : '',
            'hide_correct_answered_questions' => $this->isEnabledPageResultFlag($configuration, 'hideCorrectAnsweredQuestions', 'hide_correct_answered_questions') ? 'on' : '',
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

    private function isImmediateFeedbackType(int $feedbackType): bool
    {
        return \in_array(
            $feedbackType,
            [self::FEEDBACK_TYPE_DIRECT, self::FEEDBACK_TYPE_POPUP, self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE],
            true,
        );
    }

    private function normalizeFeedbackType(int $feedbackType): int
    {
        return \in_array(
            $feedbackType,
            [
                0,
                self::FEEDBACK_TYPE_DIRECT,
                self::FEEDBACK_TYPE_EXAM,
                self::FEEDBACK_TYPE_POPUP,
                self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE,
            ],
            true,
        ) ? $feedbackType : 0;
    }

    private function normalizeResultsDisabled(int $resultsDisabled): int
    {
        return $resultsDisabled >= 0 && $resultsDisabled <= 10 ? $resultsDisabled : 0;
    }

    private function normalizeQuestionSelectionType(int $questionSelectionType): int
    {
        return $questionSelectionType >= 1 && $questionSelectionType <= 10 ? $questionSelectionType : 1;
    }

    private function normalizeRandomByCategory(int $randomByCategory): int
    {
        return \in_array($randomByCategory, [0, 1, 2], true) ? $randomByCategory : 0;
    }

    private function normalizeRandomQuestionCount(int $random): int
    {
        if (-1 === $random) {
            return -1;
        }

        return max(0, $random);
    }

    private function normalizeBinaryInteger(int $value): int
    {
        return 1 === $value ? 1 : 0;
    }

    /**
     * @param array<int, mixed> $notifications
     */
    private function normalizeNotifications(array $notifications): string
    {
        $allowed = [1, 2, 3, 4];
        $normalized = [];
        foreach ($notifications as $notification) {
            $value = (int) $notification;
            if (\in_array($value, $allowed, true)) {
                $normalized[$value] = $value;
            }
        }

        return implode(',', array_values($normalized));
    }

    private function validatePayload(ExerciseConfiguration $data): void
    {
        if ('' === trim(strip_tags($data->title))) {
            throw new BadRequestHttpException('The exercise title is required.');
        }
    }

    private function getCategory(?int $categoryId, Course $course): ?CQuizCategory
    {
        if (null === $categoryId || $categoryId <= 0) {
            return null;
        }

        $category = $this->entityManager->createQueryBuilder()
            ->select('category')
            ->from(CQuizCategory::class, 'category')
            ->andWhere('category.id = :categoryId')
            ->andWhere('IDENTITY(category.course) = :courseId')
            ->setParameter('categoryId', $categoryId, Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (!$category instanceof CQuizCategory) {
            throw new BadRequestHttpException('The selected exercise category is invalid.');
        }

        return $category;
    }

    private function parseOptionalDate(?string $value, string $field): ?DateTime
    {
        if (null === $value || '' === trim($value)) {
            return null;
        }

        try {
            $date = new DateTime($value);
        } catch (Throwable) {
            throw new BadRequestHttpException('The '.$field.' field contains an invalid date.');
        }

        $date->setTimezone(new DateTimeZone('UTC'));

        return $date;
    }

    private function normalizeNullablePositiveInteger(?int $value): ?int
    {
        if (null === $value || $value <= 0) {
            return null;
        }

        return $value;
    }

    private function isProgressiveAdaptiveSettingEnabled(): bool
    {
        $value = $this->entityManager->getConnection()->fetchOne(
            'SELECT selected_value FROM settings WHERE category = :category AND variable = :variable LIMIT 1',
            [
                'category' => 'exercise',
                'variable' => 'quiz_question_category_destinations',
            ]
        );

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function isSettingEnabled(string $name): bool
    {
        $value = $this->settingsManager->getSetting($name, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function buildResponse(CQuiz $quiz, Course $course, ?Session $session): ExerciseConfiguration
    {
        $configuration = new ExerciseConfiguration();
        $configuration->exerciseId = (int) $quiz->getIid();
        $configuration->mode = 'edit';
        $configuration->title = $quiz->getTitle();
        $configuration->description = (string) $quiz->getDescription();
        $category = $quiz->getQuizCategory();
        $configuration->type = $quiz->getType();
        $configuration->categoryId = null !== $category && null !== $category->getId() ? (int) $category->getId() : null;
        $configuration->language = $this->getResourceLanguageIsoCode($quiz);
        $configuration->updateTitleInLearningPaths = false;
        $configuration->skillIds = $this->getSelectedSkillIds($quiz);
        $configuration->extraFieldValues = $this->getExerciseExtraFieldValues($quiz);
        $configuration->extraNotification = '';
        $configuration->lockedFields = [];
        $configuration->startTime = $this->formatDateForInput($quiz->getStartTime());
        $configuration->endTime = $this->formatDateForInput($quiz->getEndTime());
        $configuration->duration = $quiz->getDuration();
        $configuration->maxAttempt = $quiz->getMaxAttempt();
        $configuration->passPercentage = (int) ($quiz->getPassPercentage() ?? 0);
        $configuration->random = (int) $quiz->getRandom();
        $configuration->randomByCategory = (int) $quiz->getRandomByCategory();
        $configuration->categoryMatrix = $this->getCategoryMatrix($quiz);
        $configuration->randomAnswers = $quiz->getRandomAnswers();
        $configuration->showPreviousButton = $quiz->isShowPreviousButton();
        $configuration->preventBackwards = 1 === $quiz->getPreventBackwards();
        $configuration->hideAttemptsTable = $quiz->isHideAttemptsTable();
        $configuration->autoLaunch = $quiz->isAutoLaunch();
        $configuration->notifications = $this->parseNotifications($quiz->getNotifications());
        $configuration->accessCondition = (string) $quiz->getAccessCondition();
        $configuration->finalExamAccessRule = $this->finalExamAccessRuleConfigurationHelper->getFormValues($quiz);
        $configuration->sound = (string) ($quiz->getSound() ?? '');
        $configuration->feedbackType = $quiz->getFeedbackType();
        $configuration->resultsDisabled = $quiz->getResultsDisabled();
        $configuration->questionSelectionType = (int) ($quiz->getQuestionSelectionType() ?? 1);
        $configuration->displayCategoryName = 1 === $quiz->getDisplayCategoryName();
        $configuration->hideQuestionTitle = $quiz->isHideQuestionTitle();
        $configuration->hideQuestionType = $quiz->isHideQuestionType();
        $configuration->showQuestionMaxScore = $quiz->isShowQuestionMaxScore();
        $configuration->hideQuestionNumber = 1 === (int) $quiz->getHideQuestionNumber();
        $configuration->propagateNeg = 1 === $quiz->getPropagateNeg();
        $configuration->saveCorrectAnswers = (int) ($quiz->getSaveCorrectAnswers() ?? 0);
        $configuration->reviewAnswers = 1 === $quiz->getReviewAnswers();
        $configuration->expiredTime = $quiz->getExpiredTime();
        $configuration->displayChartDegreeCertainty = (int) $quiz->getDisplayChartDegreeCertainty();
        $configuration->sendEmailChartDegreeCertainty = (int) $quiz->getSendEmailChartDegreeCertainty();
        $configuration->notDisplayBalancePercentageCategorieQuestion = (int) $quiz->getNotDisplayBalancePercentageCategorieQuestion();
        $configuration->displayChartDegreeCertaintyCategory = (int) $quiz->getDisplayChartDegreeCertaintyCategory();
        $configuration->gatherQuestionsCategories = (int) $quiz->getGatherQuestionsCategories();
        $configuration->pageResultConfiguration = $this->normalizePageResultConfiguration($quiz->getPageResultConfiguration());
        $configuration->textWhenFinished = (string) $quiz->getTextWhenFinished();
        $configuration->textWhenFinishedFailure = (string) $quiz->getTextWhenFinishedFailure();
        $configuration->questionsUrl = $this->buildLegacyQuestionsUrl($quiz, $course, $session);
        $configuration->settings = $this->getSettings();
        $configuration->options = $this->getOptions($course, $quiz);
        $configuration->canCreate = true;
        $configuration->canEdit = true;

        return $configuration;
    }

    private function applyResourceLanguage(CQuiz $quiz, string $rawLanguage): void
    {
        $resourceNode = $quiz->getResourceNode();
        if (null === $resourceNode) {
            return;
        }

        $language = $this->getLanguageFromCode($rawLanguage);

        $resourceNode->setLanguage($language);
        $this->entityManager->persist($resourceNode);
    }

    private function getLanguageFromCode(string $rawLanguage): ?Language
    {
        $languageCode = trim($rawLanguage);
        if ('' === $languageCode) {
            return null;
        }

        $language = $this->entityManager->getRepository(Language::class)->findOneBy([
            'isocode' => $languageCode,
            'available' => true,
        ]);

        if (!$language instanceof Language) {
            throw new BadRequestHttpException('The selected resource language is invalid.');
        }

        return $language;
    }

    private function saveExerciseGradebookLink(
        CQuiz $quiz,
        ExerciseConfiguration $data,
        Course $course,
        ?Session $session,
    ): void {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return;
        }

        if (!$data->addToGradebook) {
            $this->gradebookLinkManager->removeLinks(
                $course,
                $session,
                GradebookLinkResourceResolver::LINK_EXERCISE,
                $exerciseId,
            );

            return;
        }

        if (null === $data->gradebookCategoryId || $data->gradebookCategoryId <= 0) {
            throw new BadRequestHttpException('A Gradebook category is required.');
        }

        $this->gradebookLinkManager->upsertLink(
            $course,
            $session,
            GradebookLinkResourceResolver::LINK_EXERCISE,
            $exerciseId,
            (int) $data->gradebookCategoryId,
            max(0.0, (float) $data->gradebookWeight),
            $data->gradebookVisible,
            0.0,
        );
    }

    private function updateLearningPathTitles(CQuiz $quiz, ExerciseConfiguration $data): void
    {
        if (!$data->updateTitleInLearningPaths || null === $quiz->getIid()) {
            return;
        }

        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(CLpItem::class, 'item')
            ->andWhere('item.itemType = :itemType')
            ->andWhere('item.path = :path')
            ->setParameter('itemType', 'quiz', Types::STRING)
            ->setParameter('path', (string) $quiz->getIid(), Types::STRING)
            ->getQuery()
            ->getResult()
        ;

        foreach ($items as $item) {
            if (!$item instanceof CLpItem) {
                continue;
            }

            $item->setTitle($quiz->getTitle());
            $this->entityManager->persist($item);
        }
    }

    private function saveCategoryMatrix(CQuiz $quiz, ExerciseConfiguration $data): void
    {
        if ([] === $data->categoryMatrix) {
            return;
        }

        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return;
        }

        $matrix = $this->normalizeCategoryMatrix($quiz, $data->categoryMatrix);
        if ([] === $matrix) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            'DELETE FROM c_quiz_rel_category WHERE exercise_id = :exerciseId',
            ['exerciseId' => $exerciseId],
            ['exerciseId' => Types::INTEGER]
        );

        foreach ($matrix as $categoryId => $categorySettings) {
            if (0 === $categoryId) {
                continue;
            }

            $connection->insert('c_quiz_rel_category', [
                'exercise_id' => $exerciseId,
                'category_id' => $categoryId,
                'count_questions' => $categorySettings['countQuestions'],
                'destinations' => $categorySettings['destinations'],
            ], [
                'exercise_id' => Types::INTEGER,
                'category_id' => Types::INTEGER,
                'count_questions' => Types::INTEGER,
                'destinations' => Types::TEXT,
            ]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $matrix
     *
     * @return array<int, array{countQuestions: int, destinations: ?string}>
     */
    private function normalizeCategoryMatrix(CQuiz $quiz, array $matrix): array
    {
        $allowedCategoryIds = $this->getAllowedCategoryMatrixIds($quiz);
        if ([] === $allowedCategoryIds) {
            return [];
        }

        $normalized = [];
        foreach ($matrix as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $categoryId = (int) ($row['categoryId'] ?? 0);
            if (!\in_array($categoryId, $allowedCategoryIds, true)) {
                continue;
            }

            $countQuestions = (int) ($row['countQuestions'] ?? -1);
            $normalized[$categoryId] = [
                'countQuestions' => max(-1, $countQuestions),
                'destinations' => $this->normalizeCategoryDestinations((string) ($row['destinations'] ?? ''), $allowedCategoryIds),
            ];
        }

        return $normalized;
    }

    /**
     * @return array<int, int>
     */
    private function getAllowedCategoryMatrixIds(CQuiz $quiz): array
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return [];
        }

        $relations = $this->entityManager->createQueryBuilder()
            ->select('relQuestion', 'question')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', $exerciseId, Types::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        $categoryIds = [];
        foreach ($relations as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (!$question instanceof CQuizQuestion) {
                continue;
            }

            $questionType = (int) $question->getType();
            if (self::MEDIA_QUESTION === $questionType || self::PAGE_BREAK === $questionType) {
                continue;
            }

            foreach ($question->getCategories() as $category) {
                if (!$category instanceof CQuizQuestionCategory || null === $category->getIid()) {
                    continue;
                }

                $categoryIds[(int) $category->getIid()] = (int) $category->getIid();
            }
        }

        if ([] === $categoryIds) {
            return [];
        }

        $categoryIds[0] = 0;

        return array_values($categoryIds);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCategoryMatrix(CQuiz $quiz): array
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return [];
        }

        $relations = $this->entityManager->createQueryBuilder()
            ->select('relQuestion', 'question')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', $exerciseId, Types::INTEGER)
            ->orderBy('relQuestion.questionOrder', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $categories = [];
        $generalQuestionCount = 0;
        foreach ($relations as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            if (!$question instanceof CQuizQuestion) {
                continue;
            }

            $questionType = (int) $question->getType();
            if (self::MEDIA_QUESTION === $questionType || self::PAGE_BREAK === $questionType) {
                continue;
            }

            $questionCategories = $question->getCategories();
            if (0 === $questionCategories->count()) {
                $generalQuestionCount++;

                continue;
            }

            foreach ($questionCategories as $category) {
                if (!$category instanceof CQuizQuestionCategory || null === $category->getIid()) {
                    continue;
                }

                $categoryId = (int) $category->getIid();
                if (!isset($categories[$categoryId])) {
                    $categories[$categoryId] = [
                        'categoryId' => $categoryId,
                        'title' => $category->getTitle(),
                        'availableQuestions' => 0,
                    ];
                }

                $categories[$categoryId]['availableQuestions']++;
            }
        }

        if ([] === $categories) {
            return [];
        }

        uasort(
            $categories,
            static fn (array $left, array $right): int => strcasecmp((string) $left['title'], (string) $right['title'])
        );

        $savedCategorySettings = $this->getSavedCategoryQuestionSettings($exerciseId);
        $matrix = [];
        foreach ($categories as $category) {
            $categoryId = (int) $category['categoryId'];
            $matrix[] = [
                'categoryId' => $categoryId,
                'title' => (string) $category['title'],
                'availableQuestions' => (int) $category['availableQuestions'],
                'countQuestions' => $savedCategorySettings[$categoryId]['countQuestions'] ?? -1,
                'destinations' => $savedCategorySettings[$categoryId]['destinations'] ?? '',
            ];
        }

        $matrix[] = [
            'categoryId' => 0,
            'title' => 'General',
            'availableQuestions' => $generalQuestionCount,
            'countQuestions' => $savedCategorySettings[0]['countQuestions'] ?? (0 === $generalQuestionCount ? 0 : -1),
            'destinations' => $savedCategorySettings[0]['destinations'] ?? '',
        ];

        return $matrix;
    }

    /**
     * @param array<int, int> $allowedCategoryIds
     */
    private function normalizeCategoryDestinations(string $destinations, array $allowedCategoryIds): ?string
    {
        $destinations = trim($destinations);
        if ('' === $destinations) {
            return null;
        }

        $items = [];
        foreach (explode('@@', $destinations) as $item) {
            $item = trim($item);
            if ('' === $item || !str_contains($item, ':')) {
                continue;
            }

            [$threshold, $categoryId] = array_pad(explode(':', $item, 2), 2, '0');
            $thresholdValue = max(0, min(100, (int) $threshold));
            $destinationCategoryId = max(0, (int) $categoryId);
            if (0 !== $destinationCategoryId && !\in_array($destinationCategoryId, $allowedCategoryIds, true)) {
                continue;
            }

            $items[$thresholdValue] = $thresholdValue.':'.$destinationCategoryId;
        }

        if ([] === $items) {
            return null;
        }

        ksort($items);

        return implode('@@', array_values($items));
    }

    /**
     * @return array<int, array{countQuestions: int, destinations: string}>
     */
    private function getSavedCategoryQuestionSettings(int $exerciseId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT category_id, count_questions, destinations FROM c_quiz_rel_category WHERE exercise_id = :exerciseId',
            ['exerciseId' => $exerciseId],
            ['exerciseId' => Types::INTEGER]
        );

        $settings = [];
        foreach ($rows as $row) {
            $settings[(int) $row['category_id']] = [
                'countQuestions' => (int) $row['count_questions'],
                'destinations' => (string) ($row['destinations'] ?? ''),
            ];
        }

        return $settings;
    }

    /**
     * @return array<string, bool>
     */
    private function getSettings(): array
    {
        return [
            'allowExerciseCategories' => $this->isSettingEnabled('exercise.allow_exercise_categories'),
            'allowQuizResultsPageConfig' => $this->isSettingEnabled('exercise.allow_quiz_results_page_config'),
            'allowExerciseAutoLaunch' => $this->isSettingEnabled('exercise.allow_exercise_auto_launch'),
            'enableExerciseAutoLaunch' => $this->isSettingEnabled('exercise.enable_exercise_auto_launch'),
            'hideAttemptsTableOnStartPage' => $this->isSettingEnabled('exercise.quiz_hide_attempts_table_on_start_page'),
            'limitTeacherAccess' => $this->isSettingEnabled('exercise.limit_exercise_teacher_access'),
            'allowNotificationSettingPerExercise' => $this->isSettingEnabled('exercise.allow_notification_setting_per_exercise'),
            'allowHideQuestionNumberSetting' => $this->isSettingEnabled('exercise.quiz_hide_question_number'),
            'enableQuizScenario' => $this->isSettingEnabled('enable_quiz_scenario'),
            'quizQuestionCategoryDestinations' => $this->isProgressiveAdaptiveSettingEnabled(),
            'allowFinalExamAccessRule' => $this->isSettingEnabled(FinalExamAccessRule::SETTING),
        ];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function getOptions(Course $course, ?CQuiz $quiz): array
    {
        return [
            'typeOptions' => [
                ['value' => CQuiz::ALL_ON_ONE_PAGE, 'label' => 'All questions on one page'],
                ['value' => CQuiz::ONE_PER_PAGE, 'label' => 'One question per page'],
            ],
            'categoryOptions' => $this->getCategoryOptions($course),
            'languageOptions' => $this->getResourceLanguageOptions(),
            'skillOptions' => $this->getSkillOptions($quiz),
            'extraFieldDefinitions' => $this->getExtraFieldDefinitions(),
            'finalExamUserIdentifierFieldOptions' => $this->isSettingEnabled(FinalExamAccessRule::SETTING)
                ? $this->finalExamAccessRuleConfigurationHelper->getUserIdentifierFieldOptions($quiz)
                : [],
            'extraNotificationOptions' => [],
            'feedbackOptions' => $this->getFeedbackOptions($quiz),
            'resultOptions' => [
                ['value' => 0, 'label' => 'Auto-evaluation mode: show score and expected answers'],
                ['value' => 1, 'label' => 'Exam mode: Do not show score nor answers'],
                ['value' => 2, 'label' => 'Practice mode: Show score only, by category if at least one is used'],
                ['value' => 4, 'label' => 'Show score on every attempt, show correct answers only on last attempt (only works with an attempts limit)'],
                ['value' => 5, 'label' => 'Do not show the score (only when user finishes all attempts) but show feedback for each attempt.'],
                ['value' => 6, 'label' => 'Ranking mode: Do not show results details question by question and show a table with the ranking of all other users.'],
                ['value' => 7, 'label' => 'Show only global score (not question score) and show only the correct answers, do not show incorrect answers at all'],
                ['value' => 8, 'label' => 'Auto-evaluation mode and ranking'],
                ['value' => 9, 'label' => 'Show score by category on a radar/spiderweb chart'],
                ['value' => 10, 'label' => 'Show the result to the learner: Show the score, the learner choice and his feedback on each attempt, add the correct answer and his feedback when the chosen limit of attempts is reached.'],
            ],
            'questionSelectionTypeOptions' => [
                ['value' => 1, 'label' => 'Ordered by user'],
                ['value' => 2, 'label' => 'Random'],
                ['value' => 3, 'label' => 'Ordered categories alphabetically with questions ordered'],
                ['value' => 4, 'label' => 'Random categories with questions ordered'],
                ['value' => 5, 'label' => 'Ordered categories alphabetically with random questions'],
                ['value' => 6, 'label' => 'Random categories with random questions'],
            ],
            'randomByCategoryOptions' => [
                ['value' => 0, 'label' => 'No'],
                ['value' => 1, 'label' => 'Random shuffled categories'],
                ['value' => 2, 'label' => 'Random ordered categories'],
            ],
            'notificationOptions' => [
                ['value' => 2, 'label' => 'Paranoid: E-mail teacher when a student starts an exercise'],
                ['value' => 1, 'label' => 'Aware: E-mail teacher when a student ends an exercise'],
                ['value' => 3, 'label' => 'Relaxed open: E-mail teacher when a student ends an exercise, only if an open question is answered'],
                ['value' => 4, 'label' => 'Relaxed audio: E-mail teacher when a student ends an exercise, only if an oral question is answered'],
            ],
            'saveCorrectAnswerOptions' => [
                ['value' => 0, 'label' => 'Please select an option'],
                ['value' => 1, 'label' => 'Save the correct answer for the next attempt'],
                ['value' => 2, 'label' => 'Pre-fill with answers from previous attempt'],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getFeedbackOptions(?CQuiz $quiz): array
    {
        $options = [
            ['value' => 0, 'label' => 'At end of test'],
            ['value' => 2, 'label' => 'Exam (no feedback)'],
        ];

        $currentFeedbackType = (int) ($quiz?->getFeedbackType() ?? 0);
        if (
            $this->isSettingEnabled('enable_quiz_scenario')
            || \in_array($currentFeedbackType, [self::FEEDBACK_TYPE_DIRECT, self::FEEDBACK_TYPE_POPUP], true)
        ) {
            $options[] = ['value' => self::FEEDBACK_TYPE_DIRECT, 'label' => 'Adaptative test with immediate feedback'];
            $options[] = ['value' => self::FEEDBACK_TYPE_POPUP, 'label' => 'Direct pop-up mode'];
        }

        if ($this->isProgressiveAdaptiveSettingEnabled() || self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE === $currentFeedbackType) {
            $options[] = ['value' => self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE, 'label' => 'Progressive adaptive'];
        }

        return $options;
    }

    /**
     * @return array<string, bool>
     */
    private function getDefaultPageResultConfiguration(): array
    {
        return [
            'hideExpectedAnswers' => false,
            'hideTotalScore' => false,
            'hideQuestionScore' => false,
            'hideCategoryTable' => false,
            'hideCorrectAnsweredQuestions' => false,
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getResourceLanguageOptions(): array
    {
        $languages = $this->entityManager->getRepository(Language::class)->findBy(
            ['available' => true],
            ['englishName' => 'ASC']
        );

        $items = [
            ['value' => '', 'label' => 'No specific language'],
        ];

        foreach ($languages as $language) {
            if (!$language instanceof Language) {
                continue;
            }

            $items[] = [
                'value' => $language->getIsocode(),
                'label' => $language->getOriginalName() ?: $language->getEnglishName(),
            ];
        }

        return $items;
    }

    private function getResourceLanguageIsoCode(CQuiz $quiz): string
    {
        $resourceNode = $quiz->getResourceNode();
        if (null === $resourceNode) {
            return '';
        }

        $language = $resourceNode->getLanguage();
        if (!$language instanceof Language) {
            return '';
        }

        return $language->getIsocode();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCategoryOptions(Course $course): array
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
                'value' => (int) $category->getId(),
                'label' => $category->getTitle(),
            ];
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getSkillOptions(?CQuiz $quiz): array
    {
        $selectedSkillIds = $quiz instanceof CQuiz ? $this->getSelectedSkillIds($quiz) : [];

        $qb = $this->entityManager->createQueryBuilder()
            ->select('skill')
            ->from(Skill::class, 'skill')
            ->andWhere('skill.status = :status')
            ->setParameter('status', Skill::STATUS_ENABLED, Types::INTEGER)
            ->orderBy('skill.title', 'ASC')
        ;

        if ([] === $selectedSkillIds) {
            $qb
                ->andWhere('skill.acquirable = :acquirable')
                ->setParameter('acquirable', true)
            ;
        } else {
            $qb
                ->andWhere('(skill.acquirable = :acquirable OR skill.id IN (:selectedSkillIds))')
                ->setParameter('acquirable', true)
                ->setParameter('selectedSkillIds', $selectedSkillIds, ArrayParameterType::INTEGER)
            ;
        }

        $skills = $qb->getQuery()->getResult();

        $items = [];
        foreach ($skills as $skill) {
            if (!$skill instanceof Skill || null === $skill->getId()) {
                continue;
            }

            $label = $skill->getTitle();
            if ('' !== trim($skill->getShortCode())) {
                $label .= ' ('.$skill->getShortCode().')';
            }

            $items[] = [
                'value' => (int) $skill->getId(),
                'label' => $label,
            ];
        }

        return $items;
    }

    /**
     * @return array<int, int>
     */
    private function getSelectedSkillIds(CQuiz $quiz): array
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return [];
        }

        $relations = $this->entityManager->createQueryBuilder()
            ->select('relation', 'skill')
            ->from(SkillRelItem::class, 'relation')
            ->innerJoin('relation.skill', 'skill')
            ->andWhere('relation.itemType = :itemType')
            ->andWhere('relation.itemId = :itemId')
            ->andWhere('skill.status = :status')
            ->setParameter('itemType', self::SKILL_ITEM_TYPE_EXERCISE, Types::INTEGER)
            ->setParameter('itemId', $exerciseId, Types::INTEGER)
            ->setParameter('status', Skill::STATUS_ENABLED, Types::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        $ids = [];
        foreach ($relations as $relation) {
            if (!$relation instanceof SkillRelItem || null === $relation->getSkill()->getId()) {
                continue;
            }

            $ids[] = (int) $relation->getSkill()->getId();
        }

        return array_values(array_unique($ids));
    }

    private function saveExerciseSkills(CQuiz $quiz, ExerciseConfiguration $data, Course $course, ?Session $session): void
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return;
        }

        $skillIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $value): int => (int) $value, $data->skillIds),
            static fn (int $value): bool => $value > 0
        )));

        $existingRelations = $this->entityManager->getRepository(SkillRelItem::class)->findBy([
            'itemType' => self::SKILL_ITEM_TYPE_EXERCISE,
            'itemId' => $exerciseId,
        ]);
        $existingSkillIds = [];
        foreach ($existingRelations as $existingRelation) {
            if (!$existingRelation instanceof SkillRelItem || null === $existingRelation->getSkill()->getId()) {
                continue;
            }

            $existingSkillIds[(int) $existingRelation->getSkill()->getId()] = true;
        }

        if ([] === $skillIds) {
            foreach ($existingRelations as $existingRelation) {
                $this->entityManager->remove($existingRelation);
            }

            return;
        }

        $skills = $this->entityManager->createQueryBuilder()
            ->select('skill')
            ->from(Skill::class, 'skill')
            ->andWhere('skill.id IN (:skillIds)')
            ->andWhere('skill.status = :status')
            ->setParameter('skillIds', $skillIds, ArrayParameterType::INTEGER)
            ->setParameter('status', Skill::STATUS_ENABLED, Types::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        foreach ($skills as $skill) {
            if (!$skill instanceof Skill || null === $skill->getId()) {
                continue;
            }
            if (!$skill->isAcquirable() && !isset($existingSkillIds[(int) $skill->getId()])) {
                throw new BadRequestHttpException('A non-acquirable skill cannot be attached to an exercise.');
            }
        }

        foreach ($existingRelations as $existingRelation) {
            $this->entityManager->remove($existingRelation);
        }

        $userId = $this->getCurrentUserId();
        foreach ($skills as $skill) {
            if (!$skill instanceof Skill) {
                continue;
            }

            $relation = new SkillRelItem();
            $relation
                ->setSkill($skill)
                ->setItemType(self::SKILL_ITEM_TYPE_EXERCISE)
                ->setItemId($exerciseId)
                ->setIsReal(true)
                ->setRequiresValidation(false)
                ->setCreatedBy($userId)
                ->setUpdatedBy($userId)
                ->setCourseId((int) $course->getId())
            ;

            if (null !== $session && null !== $session->getId()) {
                $relation->setSessionId((int) $session->getId());
            }

            $this->entityManager->persist($relation);
        }
    }

    /**
     * @return array<int, ExtraField>
     */
    private function getExerciseExtraFields(bool $includeNotifications = false): array
    {
        $fields = $this->entityManager->createQueryBuilder()
            ->select('field', 'options')
            ->from(ExtraField::class, 'field')
            ->leftJoin('field.options', 'options')
            ->andWhere('field.itemType = :itemType')
            ->setParameter('itemType', ExtraField::EXERCISE_FIELD_TYPE, Types::INTEGER)
            ->orderBy('field.fieldOrder', 'ASC')
            ->addOrderBy('field.displayText', 'ASC')
            ->addOrderBy('options.optionOrder', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $items = [];
        foreach ($fields as $field) {
            if (!$field instanceof ExtraField) {
                continue;
            }

            if (!$includeNotifications && 'notifications' === $field->getVariable()) {
                continue;
            }

            // Edited by its own fields of the form, see FinalExamAccessRuleConfigurationHelper
            if (FinalExamAccessRule::EXERCISE_RULE_FIELD_VARIABLE === $field->getVariable()) {
                continue;
            }

            $items[] = $field;
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getExtraFieldDefinitions(): array
    {
        $items = [];
        foreach ($this->getExerciseExtraFields() as $field) {
            if (null === $field->getId() || !$this->isSupportedExtraFieldType((int) $field->getValueType())) {
                continue;
            }

            $items[] = [
                'id' => (int) $field->getId(),
                'variable' => $field->getVariable(),
                'label' => $field->getDisplayText() ?: $field->getVariable(),
                'type' => (int) $field->getValueType(),
                'defaultValue' => (string) ($field->getDefaultValue() ?? ''),
                'changeable' => true === $field->isChangeable(),
                'options' => $this->getExtraFieldOptionItems($field),
            ];
        }

        return $items;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getExtraFieldOptionItems(ExtraField $field): array
    {
        $items = [];
        foreach ($field->getOptions() as $option) {
            if (!$option instanceof ExtraFieldOptions) {
                continue;
            }

            $value = (string) ($option->getValue() ?? '');
            if ('' === $value) {
                continue;
            }

            $items[] = [
                'value' => $value,
                'label' => $option->getDisplayText() ?: $value,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function getExerciseExtraFieldValues(CQuiz $quiz): array
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        $values = [];
        foreach ($this->getExerciseExtraFields() as $field) {
            if (!$this->isSupportedExtraFieldType((int) $field->getValueType())) {
                continue;
            }

            $values[$field->getVariable()] = $this->normalizeExtraFieldValueForFrontend(
                (int) $field->getValueType(),
                (string) ($field->getDefaultValue() ?? ''),
                $field->getOptions()->count() > 0
            );
        }

        if ($exerciseId <= 0) {
            return $values;
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('value', 'field')
            ->from(ExtraFieldValues::class, 'value')
            ->innerJoin('value.field', 'field')
            ->andWhere('value.itemId = :itemId')
            ->andWhere('field.itemType = :itemType')
            ->setParameter('itemId', $exerciseId, Types::INTEGER)
            ->setParameter('itemType', ExtraField::EXERCISE_FIELD_TYPE, Types::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        foreach ($rows as $row) {
            if (!$row instanceof ExtraFieldValues) {
                continue;
            }

            $field = $row->getField();
            if (
                \in_array($field->getVariable(), ['notifications', FinalExamAccessRule::EXERCISE_RULE_FIELD_VARIABLE], true)
                || !$this->isSupportedExtraFieldType((int) $field->getValueType())
            ) {
                continue;
            }

            $values[$field->getVariable()] = $this->normalizeExtraFieldValueForFrontend(
                (int) $field->getValueType(),
                (string) ($row->getFieldValue() ?? ''),
                $field->getOptions()->count() > 0
            );
        }

        return $values;
    }

    private function saveExerciseExtraFields(CQuiz $quiz, ExerciseConfiguration $data): void
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return;
        }

        foreach ($this->getExerciseExtraFields() as $field) {
            if (null === $field->getId() || !$this->isSupportedExtraFieldType((int) $field->getValueType())) {
                continue;
            }

            $rawValue = $data->extraFieldValues[$field->getVariable()] ?? null;
            $value = $this->normalizeExtraFieldValueForStorage($field, $rawValue);
            $this->saveExtraFieldValue($field, $exerciseId, $value);
        }
    }

    private function getExerciseExtraNotification(CQuiz $quiz): string
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return '';
        }

        $row = $this->entityManager->createQueryBuilder()
            ->select('value', 'field')
            ->from(ExtraFieldValues::class, 'value')
            ->innerJoin('value.field', 'field')
            ->andWhere('value.itemId = :itemId')
            ->andWhere('field.itemType = :itemType')
            ->andWhere('field.variable = :variable')
            ->setParameter('itemId', $exerciseId, Types::INTEGER)
            ->setParameter('itemType', ExtraField::EXERCISE_FIELD_TYPE, Types::INTEGER)
            ->setParameter('variable', 'notifications', Types::STRING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $row instanceof ExtraFieldValues ? (string) ($row->getFieldValue() ?? '') : '';
    }

    private function saveExerciseExtraNotification(CQuiz $quiz, ExerciseConfiguration $data): void
    {
        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return;
        }

        $notification = trim($data->extraNotification);
        $options = $this->getExtraNotificationOptions();
        if ('' !== $notification && [] !== $options && !\in_array($notification, array_column($options, 'value'), true)) {
            throw new BadRequestHttpException('The selected finished notification is invalid.');
        }

        $field = $this->getExerciseExtraFieldByVariable('notifications');
        if (!$field instanceof ExtraField) {
            return;
        }

        $this->saveExtraFieldValue($field, $exerciseId, $notification);
    }

    private function getExerciseExtraFieldByVariable(string $variable): ?ExtraField
    {
        $field = $this->entityManager->createQueryBuilder()
            ->select('field')
            ->from(ExtraField::class, 'field')
            ->andWhere('field.itemType = :itemType')
            ->andWhere('field.variable = :variable')
            ->setParameter('itemType', ExtraField::EXERCISE_FIELD_TYPE, Types::INTEGER)
            ->setParameter('variable', $variable, Types::STRING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $field instanceof ExtraField ? $field : null;
    }

    private function saveExtraFieldValue(ExtraField $field, int $exerciseId, string $value): void
    {
        $extraValue = $this->entityManager->createQueryBuilder()
            ->select('value')
            ->from(ExtraFieldValues::class, 'value')
            ->andWhere('value.itemId = :itemId')
            ->andWhere('IDENTITY(value.field) = :fieldId')
            ->setParameter('itemId', $exerciseId, Types::INTEGER)
            ->setParameter('fieldId', (int) $field->getId(), Types::INTEGER)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (!$extraValue instanceof ExtraFieldValues) {
            $extraValue = new ExtraFieldValues();
            $extraValue->setField($field);
            $extraValue->setItemId($exerciseId);
            $extraValue->setComment('');
        }

        $extraValue->setFieldValue($value);
        $this->entityManager->persist($extraValue);
    }

    private function normalizeExtraFieldValueForStorage(ExtraField $field, mixed $rawValue): string
    {
        $type = (int) $field->getValueType();
        $hasOptions = $field->getOptions()->count() > 0;

        if (ExtraField::FIELD_TYPE_SELECT_MULTIPLE === $type || (ExtraField::FIELD_TYPE_CHECKBOX === $type && $hasOptions)) {
            if (!\is_array($rawValue)) {
                return '';
            }

            return implode(';', array_values(array_filter(
                array_map(static fn (mixed $value): string => trim((string) $value), $rawValue),
                static fn (string $value): bool => '' !== $value
            )));
        }

        if (ExtraField::FIELD_TYPE_CHECKBOX === $type) {
            return true === $rawValue || '1' === (string) $rawValue || 'on' === strtolower((string) $rawValue) ? '1' : '0';
        }

        return trim((string) $rawValue);
    }

    private function normalizeExtraFieldValueForFrontend(int $type, string $value, bool $hasOptions): mixed
    {
        if (ExtraField::FIELD_TYPE_SELECT_MULTIPLE === $type || (ExtraField::FIELD_TYPE_CHECKBOX === $type && $hasOptions)) {
            if ('' === trim($value)) {
                return [];
            }

            return array_values(array_filter(explode(';', $value), static fn (string $item): bool => '' !== trim($item)));
        }

        if (ExtraField::FIELD_TYPE_CHECKBOX === $type) {
            return true === $value || '1' === $value || 'on' === strtolower($value);
        }

        return $value;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getExtraNotificationOptions(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeExtraNotificationSettings(mixed $rawValue): array
    {
        if (\is_array($rawValue)) {
            return $rawValue;
        }

        if (!\is_string($rawValue) || '' === trim($rawValue)) {
            return [];
        }

        $decoded = json_decode($rawValue, true);
        if (\is_array($decoded)) {
            return $decoded;
        }

        return [];
    }

    private function isSupportedExtraFieldType(int $type): bool
    {
        return \in_array($type, [
            ExtraField::FIELD_TYPE_TEXT,
            ExtraField::FIELD_TYPE_TEXTAREA,
            ExtraField::FIELD_TYPE_RADIO,
            ExtraField::FIELD_TYPE_SELECT,
            ExtraField::FIELD_TYPE_SELECT_MULTIPLE,
            ExtraField::FIELD_TYPE_DATE,
            ExtraField::FIELD_TYPE_DATETIME,
            ExtraField::FIELD_TYPE_CHECKBOX,
            ExtraField::FIELD_TYPE_INTEGER,
            ExtraField::FIELD_TYPE_FLOAT,
        ], true);
    }

    private function getCurrentUserId(): int
    {
        $user = $this->security->getUser();
        if (!\is_object($user) || !method_exists($user, 'getId')) {
            throw new AccessDeniedHttpException('A valid user is required.');
        }

        return (int) $user->getId();
    }

    /**
     * @return array<int, int>
     */
    private function parseNotifications(?string $notifications): array
    {
        if (null === $notifications || '' === trim($notifications)) {
            return [];
        }

        return array_values(array_filter(
            array_map(
                static fn (string $value): int => (int) trim($value),
                explode(',', $notifications)
            ),
            static fn (int $value): bool => $value > 0
        ));
    }

    private function formatDateForInput(?DateTimeInterface $date): ?string
    {
        if (null === $date) {
            return null;
        }

        return $date->format('Y-m-d\TH:i');
    }

    private function buildLegacyQuestionsUrl(CQuiz $quiz, Course $course, ?Session $session): string
    {
        return '/main/exercise/admin.php?'.http_build_query([
            'exerciseId' => (int) $quiz->getIid(),
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
        ]);
    }
}
