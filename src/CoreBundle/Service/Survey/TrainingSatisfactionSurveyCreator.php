<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Survey;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Service\Mcp\McpTextAiService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\CourseBundle\Repository\CSurveyRepository;
use DateInterval;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class TrainingSatisfactionSurveyCreator
{
    public function __construct(
        private CSurveyRepository $surveyRepository,
        private EntityManagerInterface $entityManager,
        private McpTextAiService $aiService,
        private AiDisclosureHelper $aiDisclosureHelper,
        private SettingsManager $settingsManager,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function create(
        Course $course,
        User $user,
        string $title,
        ?string $language,
        ?string $provider,
        bool $publish,
        bool $anonymous,
        ?Session $session = null,
        string $codePrefix = 'mcp-sat',
    ): array {
        if ($this->isSurveyCreationDisabled()) {
            throw new RuntimeException('Survey creation is disabled by the platform configuration.');
        }

        $title = trim(strip_tags($title));
        if ('' === $title) {
            throw new InvalidArgumentException('The survey title is required.');
        }
        if (mb_strlen($title) > 255) {
            throw new InvalidArgumentException('The survey title cannot be longer than 255 characters.');
        }

        $language = $this->normalizeLanguage($language, $course->getCourseLanguage());
        $questionSet = $this->buildQuestionSet($user, $title, $language, $provider);
        $providerUsed = $questionSet['_provider'] ?? null;
        unset($questionSet['_provider']);

        $visibility = $publish
            ? ResourceLink::VISIBILITY_PUBLISHED
            : ResourceLink::VISIBILITY_DRAFT;

        $availableFrom = new DateTime();
        $availableUntil = (clone $availableFrom)->add(new DateInterval('P1Y'));

        $survey = (new CSurvey())
            ->setCode($this->generateCode((int) $course->getId(), $codePrefix))
            ->setTitle($title)
            ->setSubtitle('')
            ->setLang($language)
            ->setAvailFrom($availableFrom)
            ->setAvailTill($availableUntil)
            ->setIsShared('0')
            ->setTemplate('template')
            ->setIntro((string) $questionSet['introduction'])
            ->setSurveythanks((string) $questionSet['thanks'])
            ->setAnonymous($anonymous ? '1' : '0')
            ->setVisibleResults(0)
            ->setDisplayQuestionNumber(true)
            ->setOneQuestionPerPage(false)
            ->setShuffle(false)
            ->setDuration(null)
            ->setSurveyType(0)
            ->setShowFormProfile(0)
            ->setFormFields('')
            ->setParent($course)
            ->setCreator($user)
            ->addCourseLink($course, $session, null, $visibility)
        ;

        $this->surveyRepository->create($survey);
        $surveyId = (int) $survey->getIid();

        $createdQuestions = [];
        foreach ($questionSet['questions'] as $index => $definition) {
            $question = (new CSurveyQuestion())
                ->setSurvey($survey)
                ->setSurveyQuestion((string) $definition['text'])
                ->setSurveyQuestionComment('')
                ->setType((string) $definition['type'])
                ->setDisplay('vertical')
                ->setSort($index + 1)
                ->setSharedQuestionId(0)
                ->setMaxValue(0)
                ->setIsMandatory((bool) $definition['required'])
            ;

            $this->entityManager->persist($question);
            $this->entityManager->flush();

            $options = [];
            foreach ($definition['options'] as $optionIndex => $optionText) {
                $option = (new CSurveyQuestionOption())
                    ->setSurvey($survey)
                    ->setQuestion($question)
                    ->setOptionText((string) $optionText)
                    ->setSort($optionIndex + 1)
                    ->setValue($optionIndex + 1)
                ;
                $this->entityManager->persist($option);
                $options[] = (string) $optionText;
            }

            $createdQuestions[] = [
                'question_id' => (int) $question->getIid(),
                'text' => $question->getSurveyQuestion(),
                'type' => $question->getType(),
                'required' => $question->isMandatory(),
                'options' => $options,
            ];
        }

        $this->entityManager->flush();

        $verificationQueryBuilder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(surveyVerification.iid)')
            ->from(CSurvey::class, 'surveyVerification')
            ->innerJoin('surveyVerification.resourceNode', 'verificationNode')
            ->innerJoin('verificationNode.resourceLinks', 'verificationLink')
            ->andWhere('surveyVerification.iid = :surveyId')
            ->andWhere('IDENTITY(verificationLink.course) = :courseId')
            ->andWhere('verificationLink.group IS NULL')
            ->andWhere('verificationLink.userGroup IS NULL')
            ->andWhere('verificationLink.user IS NULL')
            ->setParameter('surveyId', $surveyId, Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
        ;

        if (null === $session) {
            $verificationQueryBuilder->andWhere('verificationLink.session IS NULL');
        } else {
            $verificationQueryBuilder
                ->andWhere('IDENTITY(verificationLink.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        }

        $verifiedInCourse = (int) $verificationQueryBuilder
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;

        if (!$verifiedInCourse) {
            throw new RuntimeException('Chamilo created the survey but it could not be verified in the selected course.');
        }

        if (null !== $providerUsed) {
            $this->aiDisclosureHelper->logAudit(
                targetKey: 'survey:'.$surveyId,
                userId: (int) $user->getId(),
                meta: [
                    'feature' => 'mcp_training_satisfaction_survey',
                    'provider' => $providerUsed,
                    'question_count' => \count($createdQuestions),
                    'anonymous' => $anonymous,
                    'published' => $publish,
                ],
                courseId: (int) $course->getId(),
                sessionId: 0,
            );
        }

        return [
            'survey_id' => $surveyId,
            'resource_node_id' => (int) $survey->getResourceNode()?->getId(),
            'title' => $survey->getTitle(),
            'language' => $language,
            'anonymous' => $anonymous,
            'published' => $publish,
            'verified_in_course' => $verifiedInCourse,
            'question_count' => \count($createdQuestions),
            'provider_used' => $providerUsed,
            'ai_assisted' => null !== $providerUsed,
            'questions' => $createdQuestions,
            'content_url' => '/resources/survey/'
                .(int) $course->getResourceNode()?->getId()
                .'/'.$surveyId
                .'/questions?cid='.(int) $course->getId()
                .(null !== $session ? '&sid='.(int) $session->getId() : ''),
        ];
    }

    private function isSurveyCreationDisabled(): bool
    {
        $value = $this->settingsManager->getSetting('survey.hide_survey_edition', true);

        return true === $value || 'true' === $value || '*' === $value;
    }

    private function normalizeLanguage(?string $language, string $courseLanguage): string
    {
        $language = null !== $language ? trim($language) : '';
        if ('' === $language) {
            $language = trim($courseLanguage);
        }
        if ('' === $language) {
            $language = 'en';
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,20}$/', $language)) {
            throw new InvalidArgumentException('The survey language code is invalid.');
        }

        return $language;
    }

    private function generateCode(int $courseId, string $prefix): string
    {
        $prefix = strtolower(trim($prefix));
        $prefix = preg_replace('/[^a-z0-9_-]+/', '-', $prefix) ?? 'survey';
        $prefix = trim($prefix, '-_');
        if ('' === $prefix) {
            $prefix = 'survey';
        }

        return mb_substr(
            $prefix.'-'.$courseId.'-'.date('YmdHis').'-'.bin2hex(random_bytes(2)),
            0,
            40,
        );
    }

    /**
     * @return array{
     *     introduction: string,
     *     thanks: string,
     *     questions: list<array{
     *         text: string,
     *         type: 'multiplechoice'|'yesno'|'open',
     *         required: bool,
     *         options: list<string>
     *     }>,
     *     _provider?: string
     * }
     */
    private function buildQuestionSet(
        User $user,
        string $title,
        string $language,
        ?string $provider,
    ): array {
        $provider = null !== $provider ? trim($provider) : '';
        if ('' === $provider) {
            return $this->fallbackQuestions($language);
        }

        $result = $this->aiService->requestJson(
            $user,
            $provider,
            <<<'PROMPT'
Return JSON only using this schema:
{
  "introduction": "short survey introduction",
  "thanks": "short thank-you message",
  "questions": [
    {"text":"...", "type":"multiplechoice", "required":true, "options":["...", "...", "...", "...", "..."]},
    {"text":"...", "type":"yesno", "required":true, "options":["Yes", "No"]},
    {"text":"...", "type":"open", "required":false, "options":[]}
  ]
}
Create exactly seven training-satisfaction questions: five five-option satisfaction questions, one recommendation yes/no question, and one open comments question. Write everything in the requested language.
PROMPT,
            'Survey title: '.$title."\nLanguage: ".$language,
            2500,
        );

        $normalized = $this->normalizeGeneratedQuestions($result);
        $normalized['_provider'] = (string) $result['_provider'];

        return $normalized;
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array{
     *     introduction: string,
     *     thanks: string,
     *     questions: list<array{
     *         text: string,
     *         type: 'multiplechoice'|'yesno'|'open',
     *         required: bool,
     *         options: list<string>
     *     }>
     * }
     */
    private function normalizeGeneratedQuestions(array $result): array
    {
        $questions = $result['questions'] ?? null;
        if (!\is_array($questions) || 7 !== \count($questions)) {
            throw new RuntimeException('The AI model returned an invalid satisfaction survey.');
        }

        $normalized = [];
        foreach ($questions as $question) {
            if (!\is_array($question)) {
                throw new RuntimeException('The AI model returned an invalid survey question.');
            }

            $type = (string) ($question['type'] ?? '');
            if (!\in_array($type, ['multiplechoice', 'yesno', 'open'], true)) {
                throw new RuntimeException('The AI model returned an unsupported survey question type.');
            }

            $text = trim(strip_tags((string) ($question['text'] ?? '')));
            $options = \is_array($question['options'] ?? null)
                ? array_values(array_filter(array_map(
                    static fn (mixed $option): string => trim(strip_tags((string) $option)),
                    $question['options'],
                )))
                : [];

            if ('' === $text) {
                throw new RuntimeException('The AI model returned an empty survey question.');
            }
            if ('multiplechoice' === $type && 5 !== \count($options)) {
                throw new RuntimeException('A satisfaction question must contain five options.');
            }
            if ('yesno' === $type && 2 !== \count($options)) {
                throw new RuntimeException('The recommendation question must contain two options.');
            }
            if ('open' === $type) {
                $options = [];
            }

            $normalized[] = [
                'text' => mb_substr($text, 0, 2000),
                'type' => $type,
                'required' => (bool) ($question['required'] ?? false),
                'options' => $options,
            ];
        }

        return [
            'introduction' => mb_substr(trim(strip_tags((string) ($result['introduction'] ?? ''))), 0, 4000),
            'thanks' => mb_substr(trim(strip_tags((string) ($result['thanks'] ?? ''))), 0, 4000),
            'questions' => $normalized,
        ];
    }

    /**
     * @return array{
     *     introduction: string,
     *     thanks: string,
     *     questions: list<array{
     *         text: string,
     *         type: 'multiplechoice'|'yesno'|'open',
     *         required: bool,
     *         options: list<string>
     *     }>
     * }
     */
    private function fallbackQuestions(string $language): array
    {
        $scale = [
            $this->translator->trans('Very satisfied', [], null, $language),
            $this->translator->trans('Satisfied', [], null, $language),
            $this->translator->trans('Neutral', [], null, $language),
            $this->translator->trans('Dissatisfied', [], null, $language),
            $this->translator->trans('Very dissatisfied', [], null, $language),
        ];

        $texts = [
            $this->translator->trans('How satisfied are you with the overall quality of the training?', [], null, $language),
            $this->translator->trans('How satisfied are you with the relevance of the content?', [], null, $language),
            $this->translator->trans('How satisfied are you with the clarity of the explanations?', [], null, $language),
            $this->translator->trans('How satisfied are you with the organization and pace of the training?', [], null, $language),
            $this->translator->trans('How satisfied are you with the practical usefulness of what you learned?', [], null, $language),
        ];

        $questions = [];
        foreach ($texts as $text) {
            $questions[] = [
                'text' => $text,
                'type' => 'multiplechoice',
                'required' => true,
                'options' => $scale,
            ];
        }

        $questions[] = [
            'text' => $this->translator->trans('Would you recommend this training to other people?', [], null, $language),
            'type' => 'yesno',
            'required' => true,
            'options' => [$this->translator->trans('Yes', [], null, $language), $this->translator->trans('No', [], null, $language)],
        ];
        $questions[] = [
            'text' => $this->translator->trans('What should we improve in future editions?', [], null, $language),
            'type' => 'open',
            'required' => false,
            'options' => [],
        ];

        return [
            'introduction' => $this->translator->trans('Your feedback will help us improve future training sessions.', [], null, $language),
            'thanks' => $this->translator->trans('Thank you for sharing your feedback.', [], null, $language),
            'questions' => $questions,
        ];
    }
}
