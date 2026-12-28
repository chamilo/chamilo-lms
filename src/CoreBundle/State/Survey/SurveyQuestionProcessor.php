<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Survey;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Survey\SurveyQuestion;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\SurveyHelper;
use Chamilo\CoreBundle\Service\Survey\SurveyPersonalityManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyPersonalityCategory;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\CourseBundle\Repository\CSurveyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProcessorInterface<SurveyQuestion, SurveyQuestion>
 */
final readonly class SurveyQuestionProcessor implements ProcessorInterface
{
    use SurveyPersonalitySupportTrait;

    /**
     * @var array<int, string>
     */
    private const array SUPPORTED_TYPES = [
        'yesno',
        'multiplechoice',
        'multipleresponse',
        'dropdown',
        'open',
        'comment',
        'pagebreak',
        'score',
        'percentage',
        'multiplechoiceother',
        'selectivedisplay',
        'personality_choice',
        'personality_agreement',
        'personality_scale',
        'personality_order',
    ];

    /**
     * @var array<int, string>
     */
    private const array OPTION_TYPES = [
        'yesno',
        'multiplechoice',
        'multipleresponse',
        'dropdown',
        'score',
        'percentage',
        'multiplechoiceother',
        'selectivedisplay',
        'personality_choice',
        'personality_agreement',
        'personality_scale',
        'personality_order',
    ];

    /**
     * @var array<int, string>
     */
    private const array DISPLAY_TYPES = [
        'yesno',
        'multiplechoice',
        'multipleresponse',
        'multiplechoiceother',
        'selectivedisplay',
    ];

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CSurveyRepository $surveyRepository,
        private SettingsManager $settingsManager,
        private SurveyQuestionProvider $surveyQuestionProvider,
        private SurveyHelper $surveyHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): SurveyQuestion
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        if (!$this->surveyHelper->canManage()) {
            throw new AccessDeniedHttpException('You are not allowed to manage surveys in this context.');
        }

        $surveyId = isset($uriVariables['surveyId']) ? (int) $uriVariables['surveyId'] : 0;
        if ($surveyId <= 0) {
            throw new BadRequestHttpException('A valid survey id is required.');
        }

        $payload = $this->getPayload($request, $data);

        $survey = $this->getSurveyFromCurrentContext($surveyId, $course, $session);
        $this->assertPersonalitySurveySupported($survey);
        $this->assertCanWriteSurvey($survey);
        $this->surveyHelper->assertCanModifyInContext($survey, $course, $session);

        $operationName = (string) $operation->getName();
        $questionId = isset($uriVariables['questionId']) ? (int) $uriVariables['questionId'] : 0;

        if ('post_survey_question' === $operationName) {
            $this->createQuestion($survey, $payload);
        } elseif ('put_survey_question' === $operationName) {
            $this->updateQuestion($survey, $questionId, $payload);
        } elseif ('delete_survey_question' === $operationName) {
            $this->deleteQuestion($survey, $questionId);
        } elseif ('post_survey_question_move' === $operationName) {
            $this->moveQuestion($survey, $questionId, (string) ($payload['direction'] ?? ''));
        } elseif ('post_survey_question_copy' === $operationName) {
            $this->copyQuestion($survey, $questionId);
        } else {
            throw new BadRequestHttpException('Unsupported survey question operation.');
        }

        // The renumbering reads the order from the database: a move or a deletion must be there first.
        $this->entityManager->flush();
        $this->normalizeSortOrder($survey);
        $this->entityManager->flush();

        return $this->surveyQuestionProvider->buildResponse($survey, $course, $session);
    }

    private function assertCanWriteSurvey(CSurvey $survey): void
    {
        if (3 === $survey->getSurveyType()) {
            throw new BadRequestHttpException('Meeting polls must be managed from the meeting poll view.');
        }

        if ($this->isSurveyEditionHidden($survey)) {
            throw new AccessDeniedHttpException('This survey cannot be edited because edition is disabled by configuration.');
        }

        if ($this->surveyHasAnswers($survey) && !$this->isSettingEnabled('survey.survey_allow_answered_question_edit')) {
            throw new AccessDeniedHttpException('This survey already has answers and question editing is disabled by configuration.');
        }
    }

    private function getSurveyFromCurrentContext(int $surveyId, Course $course, ?Session $session): CSurvey
    {
        $survey = $this->surveyRepository->find($surveyId);
        if (!$survey instanceof CSurvey) {
            throw new NotFoundHttpException('The requested survey was not found.');
        }

        if ($this->isSurveyInContext($survey, $course, $session)) {
            return $survey;
        }

        throw new AccessDeniedHttpException('The requested survey does not belong to the current course context.');
    }

    private function isSurveyInContext(CSurvey $survey, Course $course, ?Session $session): bool
    {
        $contexts = [$session];
        if (null !== $session && $this->isSettingEnabled('survey.show_surveys_base_in_sessions')) {
            $contexts[] = null;
        }

        foreach ($contexts as $currentSession) {
            $queryBuilder = $this->surveyRepository->getResourcesByCourse(
                $course,
                $currentSession,
                null,
                null,
                false,
                true,
            );

            $queryBuilder
                ->andWhere('resource.iid = :surveyId')
                ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ;

            if (null !== $queryBuilder->getQuery()->getOneOrNullResult()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function getPayload(Request $request, mixed $data): array
    {
        if ($data instanceof SurveyQuestion) {
            return [
                'questionId' => $data->questionId,
                'question' => $data->question,
                'comment' => $data->comment,
                'type' => $data->type,
                'display' => $data->display,
                'isRequired' => $data->isRequired,
                'maxValue' => $data->maxValue,
                'parentQuestionId' => $data->parentQuestionId,
                'parentOptionId' => $data->parentOptionId,
                'direction' => $data->direction,
                'options' => $data->options,
            ];
        }

        $content = trim($request->getContent());
        if ('' === $content) {
            return [];
        }

        $payload = json_decode($content, true);
        if (!\is_array($payload)) {
            throw new BadRequestHttpException('The request payload is invalid.');
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createQuestion(CSurvey $survey, array $payload): CSurveyQuestion
    {
        $this->validateQuestionPayload($payload, false);
        $this->assertPersonalityQuestion($survey, $payload);
        $type = (string) $payload['type'];

        $question = new CSurveyQuestion();
        $question
            ->setSurvey($survey)
            ->setSurveyQuestion((string) $payload['question'])
            ->setSurveyQuestionComment((string) ($payload['comment'] ?? ''))
            ->setType($type)
            ->setDisplay($this->getDisplayValue($type, (string) ($payload['display'] ?? 'vertical')))
            ->setMaxValue($this->getMaxValue($type, $payload))
            ->setSort($this->getNextSort($survey))
            ->setSharedQuestionId(0)
            ->setIsMandatory(\in_array($type, SurveyPersonalityManager::QUESTION_TYPES, true) || $this->getRequiredValue($payload))
        ;
        $this->applyParentDependency($survey, $question, $payload);

        $this->entityManager->persist($question);
        $this->entityManager->flush();
        $this->saveOptions($survey, $question, $payload);

        return $question;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function updateQuestion(CSurvey $survey, int $questionId, array $payload): CSurveyQuestion
    {
        $question = $this->getQuestion($survey, $questionId);
        $payload['type'] = $question->getType();
        $this->validateQuestionPayload($payload, true);
        $this->assertPersonalityQuestion($survey, $payload);
        $type = $question->getType();

        $question
            ->setSurveyQuestion((string) $payload['question'])
            ->setSurveyQuestionComment((string) ($payload['comment'] ?? ''))
            ->setDisplay($this->getDisplayValue($type, (string) ($payload['display'] ?? 'vertical')))
            ->setMaxValue($this->getMaxValue($type, $payload))
            ->setIsMandatory(\in_array($type, SurveyPersonalityManager::QUESTION_TYPES, true) || $this->getRequiredValue($payload))
        ;
        $this->applyParentDependency($survey, $question, $payload);

        $this->entityManager->persist($question);
        $this->saveOptions($survey, $question, $payload);

        return $question;
    }

    private function deleteQuestion(CSurvey $survey, int $questionId): void
    {
        $question = $this->getQuestion($survey, $questionId);
        $this->entityManager->remove($question);
    }

    private function copyQuestion(CSurvey $survey, int $questionId): void
    {
        $source = $this->getQuestion($survey, $questionId);
        $question = new CSurveyQuestion();
        $question
            ->setSurvey($survey)
            ->setSurveyQuestion($source->getSurveyQuestion())
            ->setSurveyQuestionComment((string) $source->getSurveyQuestionComment())
            ->setType($source->getType())
            ->setDisplay($source->getDisplay())
            ->setMaxValue((int) ($source->getMaxValue() ?? 0))
            ->setSort($this->getNextSort($survey))
            ->setSharedQuestionId(0)
            ->setIsMandatory($source->isMandatory())
            ->setParent($source->getParent())
            ->setParentOption($source->getParentOption())
        ;

        $this->entityManager->persist($question);
        $this->entityManager->flush();

        foreach ($source->getOptions() as $sourceOption) {
            if (!$sourceOption instanceof CSurveyQuestionOption) {
                continue;
            }

            $option = new CSurveyQuestionOption();
            $option
                ->setSurvey($survey)
                ->setQuestion($question)
                ->setOptionText($sourceOption->getOptionText())
                ->setValue($sourceOption->getValue())
                ->setSort($sourceOption->getSort())
            ;
            $this->entityManager->persist($option);
        }
    }

    private function moveQuestion(CSurvey $survey, int $questionId, string $direction): void
    {
        if (!\in_array($direction, ['up', 'down'], true)) {
            throw new BadRequestHttpException('The move direction is invalid.');
        }

        $questions = $this->getOrderedQuestions($survey);
        $currentIndex = null;
        foreach ($questions as $index => $question) {
            if ((int) $question->getIid() === $questionId) {
                $currentIndex = $index;

                break;
            }
        }

        if (null === $currentIndex) {
            throw new NotFoundHttpException('The requested question was not found.');
        }

        $targetIndex = 'up' === $direction ? $currentIndex - 1 : $currentIndex + 1;
        if (!isset($questions[$targetIndex])) {
            return;
        }

        $currentQuestion = $questions[$currentIndex];
        $targetQuestion = $questions[$targetIndex];
        $currentSort = $currentQuestion->getSort();
        $currentQuestion->setSort($targetQuestion->getSort());
        $targetQuestion->setSort($currentSort);
        $this->entityManager->persist($currentQuestion);
        $this->entityManager->persist($targetQuestion);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertPersonalityQuestion(CSurvey $survey, array $payload): void
    {
        $type = (string) ($payload['type'] ?? '');
        $personalityType = \in_array($type, SurveyPersonalityManager::QUESTION_TYPES, true);
        if (1 !== $survey->getSurveyType()) {
            if ($personalityType) {
                throw new BadRequestHttpException('Personality questions require a personality survey.');
            }

            return;
        }
        if (!$personalityType && 'pagebreak' !== $type) {
            throw new BadRequestHttpException('Only personality questions and page breaks can be added to this survey.');
        }
        if (!$personalityType) {
            return;
        }
        $validCategories = [];
        foreach ($this->entityManager->getRepository(CSurveyPersonalityCategory::class)->findBy(['survey' => $survey]) as $category) {
            $validCategories[(int) $category->getIid()] = true;
        }
        if (\count($validCategories) < 2) {
            throw new BadRequestHttpException('Please create at least two personality categories first.');
        }
        $options = $this->normalizePayloadOptions((array) ($payload['options'] ?? []), $type);
        foreach ($options as $option) {
            if (!isset($validCategories[(int) ($option['value'] ?? 0)])) {
                throw new BadRequestHttpException('Every personality option must belong to a category in this survey.');
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validateQuestionPayload(array $payload, bool $isEdit): void
    {
        $type = (string) ($payload['type'] ?? '');
        if (!\in_array($type, self::SUPPORTED_TYPES, true)) {
            throw new BadRequestHttpException('This question type is not supported by the new survey editor yet.');
        }

        if ('' === trim(strip_tags((string) ($payload['question'] ?? '')))) {
            throw new BadRequestHttpException('The question text is required.');
        }

        if (!\in_array($type, self::OPTION_TYPES, true)) {
            return;
        }

        if ('percentage' === $type) {
            return;
        }

        if ('score' === $type && $this->getMaxValue($type, $payload) <= 0) {
            throw new BadRequestHttpException('The maximum score is required.');
        }

        $options = $this->normalizePayloadOptions((array) ($payload['options'] ?? []), $type);
        $minimumOptions = 'score' === $type ? 1 : 2;
        if (\count($options) < $minimumOptions) {
            throw new BadRequestHttpException('Please fill all answer options.');
        }

        if ($isEdit) {
            return;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyParentDependency(CSurvey $survey, CSurveyQuestion $question, array $payload): void
    {
        if ('pagebreak' === $question->getType()) {
            $question->setParent(null);
            $question->setParentOption(null);

            return;
        }

        $parentQuestionId = (int) ($payload['parentQuestionId'] ?? 0);
        $parentOptionId = (int) ($payload['parentOptionId'] ?? 0);
        if ($parentQuestionId <= 0 || $parentOptionId <= 0) {
            $question->setParent(null);
            $question->setParentOption(null);

            return;
        }

        $parentQuestion = $this->getAllowedParentQuestion($survey, $parentQuestionId, $question);
        $parentOption = $this->getAllowedParentOption($parentQuestion, $parentOptionId);
        $question->setParent($parentQuestion);
        $question->setParentOption($parentOption);
    }

    private function getAllowedParentQuestion(CSurvey $survey, int $parentQuestionId, CSurveyQuestion $currentQuestion): CSurveyQuestion
    {
        $parentQuestion = $this->entityManager->getRepository(CSurveyQuestion::class)->find($parentQuestionId);
        if (!$parentQuestion instanceof CSurveyQuestion || (int) $parentQuestion->getSurvey()->getIid() !== (int) $survey->getIid()) {
            throw new BadRequestHttpException('The selected parent question is invalid.');
        }

        if ((int) $parentQuestion->getIid() === (int) $currentQuestion->getIid()) {
            throw new BadRequestHttpException('A question cannot depend on itself.');
        }

        if (!\in_array($parentQuestion->getType(), ['yesno', 'multiplechoice', 'multipleresponse'], true)) {
            throw new BadRequestHttpException('The selected parent question type is invalid.');
        }

        if (null !== $currentQuestion->getIid() && $parentQuestion->getSort() >= $currentQuestion->getSort()) {
            throw new BadRequestHttpException('The selected parent question must be placed before this question.');
        }

        return $parentQuestion;
    }

    private function getAllowedParentOption(CSurveyQuestion $parentQuestion, int $parentOptionId): CSurveyQuestionOption
    {
        foreach ($parentQuestion->getOptions() as $option) {
            if ($option instanceof CSurveyQuestionOption && (int) $option->getIid() === $parentOptionId) {
                return $option;
            }
        }

        throw new BadRequestHttpException('The selected parent option is invalid.');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function saveOptions(CSurvey $survey, CSurveyQuestion $question, array $payload): void
    {
        $type = $question->getType();
        if (!\in_array($type, self::OPTION_TYPES, true)) {
            foreach ($question->getOptions() as $option) {
                $this->entityManager->remove($option);
            }

            return;
        }

        $payloadOptions = 'percentage' === $type
            ? $this->buildPercentageOptions()
            : $this->normalizePayloadOptions((array) ($payload['options'] ?? []), $type);

        $existingOptions = [];
        foreach ($question->getOptions() as $option) {
            if (!$option instanceof CSurveyQuestionOption || null === $option->getIid()) {
                continue;
            }

            $existingOptions[(int) $option->getIid()] = $option;
        }

        $keptOptionIds = [];
        $sort = 1;
        foreach ($payloadOptions as $payloadOption) {
            $optionId = (int) ($payloadOption['iid'] ?? 0);
            $option = $optionId > 0 && isset($existingOptions[$optionId])
                ? $existingOptions[$optionId]
                : new CSurveyQuestionOption();

            $option
                ->setSurvey($survey)
                ->setQuestion($question)
                ->setOptionText((string) $payloadOption['text'])
                ->setValue((int) ($payloadOption['value'] ?? 0))
                ->setSort($sort)
            ;
            $this->entityManager->persist($option);

            if ($optionId > 0) {
                $keptOptionIds[$optionId] = true;
            }
            $sort++;
        }

        foreach ($existingOptions as $optionId => $option) {
            if (!isset($keptOptionIds[$optionId])) {
                $this->entityManager->remove($option);
            }
        }
    }

    /**
     * @param array<int, mixed> $rawOptions
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizePayloadOptions(array $rawOptions, string $type): array
    {
        $options = [];
        foreach ($rawOptions as $rawOption) {
            if (!\is_array($rawOption)) {
                continue;
            }

            $text = trim((string) ($rawOption['text'] ?? ''));
            if ('' === trim(strip_tags($text))) {
                continue;
            }

            if ('multiplechoiceother' === $type && 'other' === strtolower($text)) {
                continue;
            }

            $options[] = [
                'iid' => isset($rawOption['iid']) ? (int) $rawOption['iid'] : 0,
                'text' => $text,
                'value' => isset($rawOption['value']) ? (int) $rawOption['value'] : 0,
            ];
        }

        if ('multiplechoiceother' === $type) {
            $options[] = [
                'iid' => 0,
                'text' => 'other',
                'value' => 0,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildPercentageOptions(): array
    {
        $options = [];
        for ($i = 1; $i <= 100; $i++) {
            $options[] = [
                'iid' => 0,
                'text' => (string) $i,
                'value' => 0,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, CSurveyQuestion>
     */
    private function getOrderedQuestions(CSurvey $survey): array
    {
        return $this->entityManager->getRepository(CSurveyQuestion::class)->findBy(
            ['survey' => $survey],
            ['sort' => 'ASC'],
        );
    }

    private function normalizeSortOrder(CSurvey $survey): void
    {
        $sort = 1;
        foreach ($this->getOrderedQuestions($survey) as $question) {
            $question->setSort($sort);
            $this->entityManager->persist($question);
            $sort++;
        }
    }

    private function getQuestion(CSurvey $survey, int $questionId): CSurveyQuestion
    {
        if ($questionId <= 0) {
            throw new BadRequestHttpException('A valid question id is required.');
        }

        $question = $this->entityManager->getRepository(CSurveyQuestion::class)->find($questionId);
        if (!$question instanceof CSurveyQuestion || (int) $question->getSurvey()->getIid() !== (int) $survey->getIid()) {
            throw new NotFoundHttpException('The requested question was not found.');
        }

        if (!\in_array($question->getType(), self::SUPPORTED_TYPES, true)) {
            throw new BadRequestHttpException('This question type is not supported by the new survey editor yet.');
        }

        return $question;
    }

    private function getNextSort(CSurvey $survey): int
    {
        $maxSort = $this->entityManager->createQueryBuilder()
            ->select('MAX(question.sort)')
            ->from(CSurveyQuestion::class, 'question')
            ->andWhere('IDENTITY(question.survey) = :surveyId')
            ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $maxSort + 1;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function getMaxValue(string $type, array $payload): int
    {
        if ('score' !== $type) {
            return 0;
        }

        $maxValue = (int) ($payload['maxValue'] ?? 0);

        return max(0, min(100, $maxValue));
    }

    private function getDisplayValue(string $type, string $display): string
    {
        if (!\in_array($type, self::DISPLAY_TYPES, true)) {
            return '';
        }

        return 'horizontal' === $display ? 'horizontal' : 'vertical';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function getRequiredValue(array $payload): bool
    {
        if (isset($payload['isRequired'])) {
            return true === $payload['isRequired'];
        }

        return $this->isSettingEnabled('survey.survey_mark_question_as_required');
    }

    private function surveyHasAnswers(CSurvey $survey): bool
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(answer.iid)')
            ->from(CSurveyAnswer::class, 'answer')
            ->andWhere('IDENTITY(answer.survey) = :surveyId')
            ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    private function isSurveyEditionHidden(CSurvey $survey): bool
    {
        $value = $this->settingsManager->getSetting('survey.hide_survey_edition', true);
        if (true === $value || 'true' === $value) {
            return true;
        }

        if ('*' === $value) {
            return true;
        }

        $surveyCode = (string) $survey->getCode();
        if ('' === $surveyCode) {
            return false;
        }

        $hiddenCodes = array_filter(array_map('trim', explode(',', (string) $value)));

        return \in_array($surveyCode, $hiddenCodes, true);
    }

    private function isSettingEnabled(string $name): bool
    {
        $value = $this->settingsManager->getSetting($name, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }
}
