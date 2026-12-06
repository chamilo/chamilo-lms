<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseAiAikenGenerator;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Service\Ai\PdfTextExtractor;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

use const PATHINFO_EXTENSION;

/**
 * @implements ProviderInterface<ExerciseAiAikenGenerator>
 */
final readonly class ExerciseAiAikenGeneratorProvider implements ProviderInterface
{
    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private AiProviderFactory $aiProviderFactory,
        private PdfTextExtractor $pdfTextExtractor,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseAiAikenGenerator
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        if (!$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('You are not allowed to use the AI Aiken generator in this context.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $textProviders = $this->getTextProviderOptions();
        $documentProviders = $this->getDocumentTabProviderOptions($textProviders);
        $courseGeneratorEnabled = $this->isCourseSettingEnabled($course, 'exercise_generator');
        $aiHelpersEnabled = $this->isSettingEnabled('ai_helpers.enable_ai_helpers');

        $response = new ExerciseAiAikenGenerator();
        $response->canManage = true;
        $response->courseExerciseGeneratorEnabled = $courseGeneratorEnabled;
        $response->aiHelpersEnabled = $aiHelpersEnabled;
        $response->enabled = $courseGeneratorEnabled && $aiHelpersEnabled && [] !== $textProviders;
        $response->language = $this->getCourseLanguage($course);
        $response->textProviders = $this->toOptionList($textProviders);
        $response->documentProviders = $this->toOptionList($documentProviders);
        $response->documentTextExtraction = [] === $this->getDocumentProviderOptions() && [] !== $documentProviders;
        $response->questionTypes = [
            ['value' => 'multiple_choice', 'label' => 'Unique answer'],
        ];
        $response->documents = [] !== $documentProviders ? $this->getDocumentItems($course) : [];
        $response->message = $this->getStatusMessage($courseGeneratorEnabled, $aiHelpersEnabled, $textProviders);

        return $response;
    }

    private function isSettingEnabled(string $settingName): bool
    {
        return 'true' === $this->settingsManager->getSetting($settingName, true);
    }

    private function isCourseSettingEnabled(Course $course, string $settingName): bool
    {
        if (!\function_exists('api_get_course_setting')) {
            return false;
        }

        $value = api_get_course_setting($settingName, $course);

        return \in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    private function getCourseLanguage(Course $course): string
    {
        if (!\function_exists('api_get_course_info_by_id')) {
            return 'en';
        }

        $courseInfo = api_get_course_info_by_id((int) $course->getId());
        if (!\is_array($courseInfo)) {
            return 'en';
        }

        $language = trim((string) ($courseInfo['language'] ?? ''));

        return '' !== $language ? $language : 'en';
    }

    /**
     * @return array<string, mixed>
     */
    private function getAiProviderConfig(): array
    {
        $providers = $this->settingsManager->getSetting('ai_helpers.ai_providers', true);
        if (\is_string($providers)) {
            $providers = json_decode($providers, true);
        }

        return \is_array($providers) ? $providers : [];
    }

    /**
     * @return array<string, string>
     */
    private function getTextProviderOptions(): array
    {
        $providerOptions = [];

        $configured = $this->getAiProviderConfig();
        foreach ($this->aiProviderFactory->getProvidersForType('text') as $key) {
            $textConfig = $configured[$key]['text'] ?? null;
            if (!\is_array($textConfig) || [] === $textConfig) {
                continue;
            }

            $model = $textConfig['model'] ?? '';
            $label = $key;
            if (\is_string($model) && '' !== trim($model)) {
                $label .= ' ('.$model.')';
            }

            $providerOptions[$key] = $label;
        }

        return $providerOptions;
    }

    /**
     * @return array<string, string>
     */
    private function getDocumentProviderOptions(): array
    {
        $providerOptions = [];

        foreach ($this->getAiProviderConfig() as $key => $config) {
            if (!\is_array($config) || !isset($config['document_process']) || !\is_array($config['document_process'])) {
                continue;
            }

            $label = (string) $key;
            $model = (string) ($config['document_process']['model'] ?? '');
            if ('' !== trim($model)) {
                $label .= ' ('.$model.')';
            }

            $providerOptions[(string) $key] = $label;
        }

        return $providerOptions;
    }

    /**
     * Providers offered by the "Test from document" tab: the ones that read a PDF themselves (document_process) or,
     * when there are none, the text providers, because the server then extracts the PDF text and sends it as text.
     *
     * @param array<string, string> $textProviders
     *
     * @return array<string, string>
     */
    private function getDocumentTabProviderOptions(array $textProviders): array
    {
        $documentProviders = $this->getDocumentProviderOptions();
        if ([] !== $documentProviders) {
            return $documentProviders;
        }

        return $this->pdfTextExtractor->isAvailable() ? $textProviders : [];
    }

    /**
     * @param array<string, string> $items
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function toOptionList(array $items): array
    {
        $options = [];
        foreach ($items as $value => $label) {
            $options[] = [
                'value' => (string) $value,
                'label' => $label,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getDocumentItems(Course $course): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT document')
            ->from(CDocument::class, 'document')
            ->innerJoin('document.resourceNode', 'node')
            ->innerJoin('node.resourceFiles', 'file')
            ->innerJoin('node.resourceLinks', 'resourceLink')
            ->where('document.filetype = :fileType')
            ->andWhere('IDENTITY(resourceLink.course) = :courseId')
            ->andWhere('resourceLink.deletedAt IS NULL')
            ->andWhere('resourceLink.endVisibilityAt IS NULL')
            ->andWhere('(resourceLink.session IS NULL OR IDENTITY(resourceLink.session) = :sessionId)')
            ->setParameter('fileType', 'file', Types::STRING)
            ->setParameter('sessionId', (int) $this->cidReqHelper->getSessionId(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->orderBy('document.iid', 'DESC')
        ;

        $documents = [];
        foreach ($queryBuilder->getQuery()->getResult() as $document) {
            if (!$document instanceof CDocument) {
                continue;
            }

            $node = $document->getResourceNode();
            if (null === $node || $node->getResourceFiles()->isEmpty()) {
                continue;
            }

            $file = $node->getResourceFiles()->first();
            if (!$file instanceof ResourceFile) {
                continue;
            }

            $filename = (string) $file->getOriginalName();
            $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
            if (!\in_array($extension, ['pdf', 'txt'], true)) {
                continue;
            }

            $title = trim((string) $node->getTitle());
            if ('' === $title) {
                $title = $filename;
            }

            $documents[] = [
                'documentId' => (int) $document->getIid(),
                'resourceFileId' => (int) $file->getId(),
                'resourceNodeId' => (int) $node->getId(),
                'title' => $title,
                'filename' => $filename,
                'mimeType' => (string) $file->getMimeType(),
                'extension' => $extension,
                'size' => null,
            ];
        }

        return $documents;
    }

    /**
     * @param array<string, string> $textProviders
     */
    private function getStatusMessage(bool $courseGeneratorEnabled, bool $aiHelpersEnabled, array $textProviders): string
    {
        if (!$courseGeneratorEnabled) {
            return 'The AI Aiken generator is disabled in this course.';
        }

        if (!$aiHelpersEnabled) {
            return 'The AI helper tool is disabled on the platform.';
        }

        if ([] === $textProviders) {
            return 'No AI text providers configured.';
        }

        return '';
    }
}
