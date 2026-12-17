<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\ApiResource\LearningPath\LearningPathBuilder;
use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiFeatureAccessHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Service\HotPotatoes\HotPotatoesArchiveService;
use Chamilo\CoreBundle\Service\HotPotatoes\HotPotatoesEntrypoints;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CToolbox;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PATHINFO_EXTENSION;
use const PHP_QUERY_RFC3986;

/** @implements ProviderInterface<LearningPathBuilder> */
final readonly class LearningPathBuilderProvider implements ProviderInterface
{
    use LearningPathStateHelperTrait;

    private const array AUDIO_EXTENSIONS = ['aac', 'm4a', 'mp3', 'ogg', 'wav', 'webm'];
    private const string DEFAULT_FINAL_ITEM_CONTENT = '<div>Congratulations! You have finished this learning path</div>((certificate)) <br />((skill))';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private SettingsManager $settingsManager,
        private CLpRepository $lpRepository,
        private CLpItemRepository $lpItemRepository,
        private CDocumentRepository $documentRepository,
        private ExtraFieldRepository $extraFieldRepository,
        private ResourceNodeRepository $resourceNodeRepository,
        private GradebookLinkManager $gradebookLinkManager,
        private AiFeatureAccessHelper $aiFeatureAccessHelper,
        private AiProviderFactory $aiProviderFactory,
        private CidReqHelper $cidReqHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LearningPathBuilder
    {
        $this->assertLearningPathTeacher($this->security);
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $group = $this->getContextGroup($this->entityManager, $this->cidReqHelper, $course);
        $filters = $context['filters'] ?? [];
        $includeLaunchUrls = \in_array(
            strtolower(trim((string) ($filters['includeLaunchUrls'] ?? ''))),
            ['1', 'true', 'yes', 'on'],
            true,
        );
        $catalogOnly = \in_array(
            strtolower(trim((string) ($filters['catalogOnly'] ?? ''))),
            ['1', 'true', 'yes', 'on'],
            true,
        );

        $lpId = (int) ($uriVariables['lpId'] ?? 0);
        $lp = $this->lpRepository->find($lpId);
        if (!$lp instanceof CLp) {
            throw new NotFoundHttpException('Learning path not found.');
        }

        $this->getEditableResourceLink($lp, $course, $session, $group, $this->security);

        $result = new LearningPathBuilder();
        $result->lpId = (int) $lp->getIid();
        $result->title = $this->plainTitle($lp->getTitle());
        $result->lpType = $lp->getLpType();
        $result->canManageStructure = CLp::LP_TYPE === $lp->getLpType()
            || (CLp::SCORM_TYPE === $lp->getLpType()
                && !str_starts_with(strtolower($lp->getPath()), 'teachcs-'));
        $result->titleAsHtml = $this->settingEnabled('editor.save_titles_as_html');
        $result->toolboxEnabled = $this->aiFeatureAccessHelper->isToolboxEnabledForCourse((int) $course->getId());

        if ($catalogOnly) {
            $documents = $this->findContextDocuments($course, $session, $group);
            $result->resources = $this->buildResources($course, $session, $group, $documents, $includeLaunchUrls);
            $result->courseLanguage = trim((string) $course->getCourseLanguage());

            return $result;
        }

        $documentsRoot = $this->documentRepository->ensureCourseDocumentsRootNode($course);
        $learningPathFolder = $this->documentRepository->ensureLearningPathDocumentFolder(
            $course,
            $session,
            $lp,
            $group,
        );
        $documents = $this->findContextDocuments($course, $session, $group);
        $result->items = $this->buildTree($lpId, $course, $session, $group, $documents);
        $result->resources = $this->buildResources($course, $session, $group, $documents, $includeLaunchUrls);
        $result->documentsRootNodeId = (int) $documentsRoot->getId();
        $result->defaultDocumentParentNodeId = (int) $learningPathFolder->getId();
        $result->courseLanguage = trim((string) $course->getCourseLanguage());
        $result->searchEnabled = $this->settingEnabled('search.search_enabled');
        $aiQuickTestFeatureEnabled = $this->aiFeatureAccessHelper->isFeatureEnabledForCourse(
            'exercise_generator',
            (int) $course->getId(),
        );
        $result->aiQuickTestProviders = $aiQuickTestFeatureEnabled
            ? $this->getAiQuickTestProviderOptions()
            : [];
        $result->aiQuickTestEnabled = [] !== $result->aiQuickTestProviders;
        $result->certificate = $this->buildCertificate($lp, $course, $session, $group);
        $result->bulkAuthorPrice = $this->buildBulkAuthorPrice($lpId);

        return $result;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function getAiQuickTestProviderOptions(): array
    {
        $configured = $this->settingsManager->getSetting('ai_helpers.ai_providers', true);
        if (\is_string($configured)) {
            $decoded = json_decode($configured, true);
            $configured = \is_array($decoded) ? $decoded : [];
        }
        if (!\is_array($configured)) {
            $configured = [];
        }

        $options = [];
        foreach ($this->aiProviderFactory->getProvidersForType('text') as $providerName) {
            $providerName = trim((string) $providerName);
            if ('' === $providerName) {
                continue;
            }

            $providerConfig = $configured[$providerName] ?? [];
            $model = '';
            if (\is_array($providerConfig)) {
                if (isset($providerConfig['text']) && \is_array($providerConfig['text'])) {
                    $model = trim((string) ($providerConfig['text']['model'] ?? ''));
                } else {
                    $model = trim((string) ($providerConfig['model'] ?? ''));
                }
            }

            $options[] = [
                'label' => '' !== $model ? $providerName.' ('.$model.')' : $providerName,
                'value' => $providerName,
            ];
        }

        return $options;
    }

    /**
     * @param CDocument[] $documents
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildTree(
        int $lpId,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        array $documents,
    ): array {
        /** @var CLpItem[] $items */
        $items = $this->lpItemRepository->createQueryBuilder('item')
            ->andWhere('item.lp = :lpId')
            ->andWhere('item.itemType != :rootType')
            ->setParameter('lpId', $lpId)
            ->setParameter('rootType', 'root')
            ->orderBy('item.displayOrder', 'ASC')
            ->addOrderBy('item.iid', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $audioDocumentsByReference = [];
        foreach ($documents as $document) {
            if (!$this->isAudioDocument($document)) {
                continue;
            }

            foreach ($this->getAudioDocumentReferences($document) as $reference) {
                if (!\array_key_exists($reference, $audioDocumentsByReference)) {
                    $audioDocumentsByReference[$reference] = $document;

                    continue;
                }

                if ($audioDocumentsByReference[$reference] !== $document) {
                    $audioDocumentsByReference[$reference] = null;
                }
            }
        }

        $itemExtraFields = $this->buildItemExtraFieldDefinitions($items);
        $rows = [];
        foreach ($items as $item) {
            $itemId = (int) $item->getIid();
            $parent = $item->getParent();
            $parentId = $parent instanceof CLpItem && 'root' !== $parent->getItemType()
                ? (int) $parent->getIid()
                : null;
            $type = trim($item->getItemType());
            $path = trim((string) $item->getPath());
            $resourceId = ctype_digit($path) ? (int) $path : 0;
            $forumId = 0;
            $editableContent = false;
            $exportConfigurable = false;
            $content = '';
            $documentParentResourceNodeId = 0;
            $resourceUrl = '';
            $audioPath = trim((string) $item->getAudio());
            $audioReference = $this->normalizeAudioReference($audioPath);
            $audioDocument = $audioDocumentsByReference[$audioReference] ?? null;
            $audioDocumentId = $audioDocument instanceof CDocument ? (int) $audioDocument->getIid() : 0;
            $audioTitle = $audioDocument instanceof CDocument ? $this->plainTitle($audioDocument->getTitle()) : '';
            $audioUrl = $audioDocument instanceof CDocument
                ? $this->buildDocumentResourceUrl($audioDocument, $course, $session, $group)
                : '';
            $maxScore = (float) ($item->getMaxScore() ?? 0.0);

            if ('thread' === $type && $resourceId > 0) {
                $thread = $this->entityManager->getRepository(CForumThread::class)->find($resourceId);
                if ($thread instanceof CForumThread && $thread->getForum() instanceof CForum) {
                    $forumId = (int) $thread->getForum()->getIid();
                }
            }

            if ('link' === $type && $resourceId > 0) {
                $link = $this->entityManager->getRepository(CLink::class)->find($resourceId);
                if ($link instanceof CLink
                    && $this->getContextResourceLink($link, $course, $session, $group) instanceof ResourceLink
                ) {
                    $resourceUrl = (string) $link->getUrl();
                }
            }

            if ('quiz' === $type && $resourceId > 0) {
                $quiz = $this->entityManager->getRepository(CQuiz::class)->find($resourceId);
                if ($quiz instanceof CQuiz
                    && $this->getContextResourceLink($quiz, $course, $session, $group) instanceof ResourceLink
                ) {
                    $maxScore = (float) $quiz->getMaxScore();
                }
            }

            if (\in_array($type, ['document', 'video', 'readout_text', 'final_item', CLpItem::TYPE_MANUAL_VALIDATION], true) && $resourceId > 0) {
                $document = $this->documentRepository->find($resourceId);
                if ($document instanceof CDocument
                    && $this->getContextResourceLink($document, $course, $session, $group) instanceof ResourceLink
                ) {
                    $resourceNode = $document->getResourceNode();
                    $resourceFile = $resourceNode?->getFirstResourceFile();
                    $mimeType = strtolower(trim((string) $resourceFile?->getMimeType()));
                    $editableContent = null !== $resourceNode && $resourceNode->hasEditableTextContent();
                    $exportConfigurable = 'document' === $type && (
                        $editableContent
                        || \in_array($mimeType, ['text/html', 'application/xhtml+xml'], true)
                    );
                    if ($editableContent) {
                        $content = $this->getDocumentContent($document);
                    }
                    $documentParentResourceNodeId = (int) ($resourceNode?->getParent()?->getId() ?? 0);
                }
            }

            $prerequisite = trim((string) $item->getPrerequisite());
            $rows[$itemId] = [
                'id' => $itemId,
                'title' => $item->getTitle(),
                'displayTitle' => $this->plainTitle($item->getTitle()),
                'description' => $this->plainTitle((string) $item->getDescription()),
                'itemType' => $type,
                'path' => $item->getPath(),
                'resourceId' => $resourceId,
                'resourceType' => $this->normalizeResourceType($type),
                'forumId' => $forumId,
                'parentId' => $parentId,
                'level' => (int) ($item->getLvl() ?? 0),
                'displayOrder' => (int) $item->getDisplayOrder(),
                'hasPrerequisite' => '' !== $prerequisite && '0' !== $prerequisite,
                'prerequisiteId' => ctype_digit($prerequisite) ? (int) $prerequisite : 0,
                'prerequisiteMinScore' => (float) $item->getPrerequisiteMinScore(),
                'prerequisiteMaxScore' => (float) $item->getPrerequisiteMaxScore(),
                'maxScore' => $maxScore,
                'masteryScore' => (float) $item->getMasteryScore(),
                'editableContent' => $editableContent,
                'exportConfigurable' => $exportConfigurable,
                'content' => $content,
                'documentParentResourceNodeId' => $documentParentResourceNodeId,
                'resourceUrl' => $resourceUrl,
                'hasAudio' => '' !== $audioPath,
                'audioDocumentId' => $audioDocumentId,
                'audioTitle' => $audioTitle,
                'audioUrl' => $audioUrl,
                'exportAllowed' => $item->isExportAllowed(),
                'isSection' => 'dir' === $type,
                'isFinal' => 'final_item' === $type,
                'extraFields' => $itemExtraFields[$itemId] ?? [],
                'children' => [],
            ];
        }

        $tree = [];
        foreach (array_keys($rows) as $itemId) {
            $parentId = $rows[$itemId]['parentId'];
            if (\is_int($parentId) && isset($rows[$parentId])) {
                $rows[$parentId]['children'][] = &$rows[$itemId];

                continue;
            }

            $tree[] = &$rows[$itemId];
        }

        return $tree;
    }

    /**
     * @param CLpItem[] $items
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function buildItemExtraFieldDefinitions(array $items): array
    {
        $fields = array_values(array_filter(
            $this->extraFieldRepository->getExtraFields(ExtraField::LP_ITEM_FIELD_TYPE),
            fn (ExtraField $field): bool => $this->itemExtraFieldAllowed($field),
        ));
        if ([] === $fields || [] === $items) {
            return [];
        }

        $itemIds = array_values(array_map(
            static fn (CLpItem $item): int => (int) $item->getIid(),
            $items,
        ));
        $fieldIds = array_values(array_filter(array_map(
            static fn (ExtraField $field): int => (int) $field->getId(),
            $fields,
        )));

        $valuesByItemAndField = [];
        if ([] !== $itemIds && [] !== $fieldIds) {
            /** @var ExtraFieldValues[] $storedValues */
            $storedValues = $this->entityManager->createQueryBuilder()
                ->select('extraFieldValue')
                ->addSelect('field')
                ->from(ExtraFieldValues::class, 'extraFieldValue')
                ->innerJoin('extraFieldValue.field', 'field')
                ->andWhere('extraFieldValue.itemId IN (:itemIds)')
                ->andWhere('field.id IN (:fieldIds)')
                ->setParameter('itemIds', $itemIds, ArrayParameterType::INTEGER)
                ->setParameter('fieldIds', $fieldIds, ArrayParameterType::INTEGER)
                ->getQuery()
                ->getResult()
            ;

            foreach ($storedValues as $storedValue) {
                $valuesByItemAndField[$storedValue->getItemId()][
                    (int) $storedValue->getField()->getId()
                ] = $storedValue;
            }
        }

        $definitionsByItem = [];
        foreach ($itemIds as $itemId) {
            foreach ($fields as $field) {
                if (!$field instanceof ExtraField || null === $field->getId()) {
                    continue;
                }

                $storedValue = $valuesByItemAndField[$itemId][(int) $field->getId()] ?? null;
                $value = $storedValue instanceof ExtraFieldValues
                    ? ($storedValue->getFieldValue() ?? '')
                    : ($field->getDefaultValue() ?? '');
                $options = [];
                foreach ($field->getOptions() as $option) {
                    $options[] = [
                        'label' => $option->getDisplayText() ?: (string) $option->getValue(),
                        'value' => (string) $option->getValue(),
                    ];
                }

                $definitionsByItem[$itemId][] = [
                    'id' => (int) $field->getId(),
                    'variable' => $field->getVariable(),
                    'label' => $field->getDisplayText() ?: $field->getVariable(),
                    'helpText' => $field->getHelperText() ?? '',
                    'valueType' => $field->getValueType(),
                    'value' => ExtraField::FIELD_TYPE_SELECT_MULTIPLE === $field->getValueType()
                        ? array_values(array_filter(
                            explode(';', $value),
                            static fn (string $item): bool => '' !== $item,
                        ))
                        : $value,
                    'options' => $options,
                    'assetName' => $storedValue instanceof ExtraFieldValues
                        ? $storedValue->getAsset()?->getOriginalName()
                        : null,
                ];
            }
        }

        return $definitionsByItem;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBulkAuthorPrice(int $lpId): array
    {
        $result = [
            'enabled' => false,
            'authorsEnabled' => false,
            'priceEnabled' => false,
            'authors' => [],
            'values' => [],
        ];
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            return $result;
        }

        $authorFlagField = $this->extraFieldRepository->findByVariable(
            ExtraField::USER_FIELD_TYPE,
            'authorlp',
        );
        $itemAuthorField = $this->extraFieldRepository->findByVariable(
            ExtraField::LP_ITEM_FIELD_TYPE,
            'authorlpitem',
        );
        $priceField = $this->extraFieldRepository->findByVariable(
            ExtraField::LP_ITEM_FIELD_TYPE,
            'price',
        );

        $authorsEnabled = $authorFlagField instanceof ExtraField && $itemAuthorField instanceof ExtraField;
        $priceEnabled = $priceField instanceof ExtraField;
        $result['authorsEnabled'] = $authorsEnabled;
        $result['priceEnabled'] = $priceEnabled;
        $result['enabled'] = $authorsEnabled || $priceEnabled;
        if (!$result['enabled']) {
            return $result;
        }

        /** @var CLpItem[] $items */
        $items = $this->lpItemRepository->createQueryBuilder('item')
            ->andWhere('item.lp = :lpId')
            ->andWhere('item.itemType != :rootType')
            ->setParameter('lpId', $lpId, Types::INTEGER)
            ->setParameter('rootType', 'root', Types::STRING)
            ->orderBy('item.displayOrder', 'ASC')
            ->addOrderBy('item.iid', 'ASC')
            ->getQuery()
            ->getResult()
        ;
        if ([] === $items) {
            return $result;
        }

        $itemIds = array_values(array_map(
            static fn (CLpItem $item): int => (int) $item->getIid(),
            $items,
        ));
        $fieldIds = [];
        if ($itemAuthorField instanceof ExtraField && null !== $itemAuthorField->getId()) {
            $fieldIds[] = (int) $itemAuthorField->getId();
        }
        if ($priceField instanceof ExtraField && null !== $priceField->getId()) {
            $fieldIds[] = (int) $priceField->getId();
        }

        $storedByItemAndField = [];
        if ([] !== $fieldIds) {
            /** @var ExtraFieldValues[] $storedValues */
            $storedValues = $this->entityManager->createQueryBuilder()
                ->select('extraFieldValue')
                ->addSelect('field')
                ->from(ExtraFieldValues::class, 'extraFieldValue')
                ->innerJoin('extraFieldValue.field', 'field')
                ->andWhere('extraFieldValue.itemId IN (:itemIds)')
                ->andWhere('field.id IN (:fieldIds)')
                ->setParameter('itemIds', $itemIds, ArrayParameterType::INTEGER)
                ->setParameter('fieldIds', $fieldIds, ArrayParameterType::INTEGER)
                ->getQuery()
                ->getResult()
            ;
            foreach ($storedValues as $storedValue) {
                $storedByItemAndField[$storedValue->getItemId()][
                    (int) $storedValue->getField()->getId()
                ] = $storedValue;
            }
        }

        $candidateAuthorIds = [];
        if ($authorsEnabled && $authorFlagField instanceof ExtraField && null !== $authorFlagField->getId()) {
            $authorFlagValues = $this->entityManager->createQueryBuilder()
                ->select('extraFieldValue.itemId AS itemId')
                ->from(ExtraFieldValues::class, 'extraFieldValue')
                ->andWhere('IDENTITY(extraFieldValue.field) = :fieldId')
                ->andWhere('extraFieldValue.fieldValue = :enabledValue')
                ->setParameter('fieldId', (int) $authorFlagField->getId(), Types::INTEGER)
                ->setParameter('enabledValue', '1', Types::STRING)
                ->getQuery()
                ->getArrayResult()
            ;
            foreach ($authorFlagValues as $authorFlagValue) {
                $authorId = (int) ($authorFlagValue['itemId'] ?? 0);
                if ($authorId > 0) {
                    $candidateAuthorIds[$authorId] = $authorId;
                }
            }
        }

        $values = [];
        $assignedAuthorIds = [];
        $itemAuthorFieldId = (int) ($itemAuthorField?->getId() ?? 0);
        $priceFieldId = (int) ($priceField?->getId() ?? 0);
        foreach ($itemIds as $itemId) {
            $authorIds = [];
            $storedAuthors = $storedByItemAndField[$itemId][$itemAuthorFieldId] ?? null;
            if ($storedAuthors instanceof ExtraFieldValues) {
                foreach (explode(';', (string) $storedAuthors->getFieldValue()) as $authorId) {
                    $authorId = (int) trim($authorId);
                    if ($authorId > 0) {
                        $authorIds[$authorId] = $authorId;
                        $assignedAuthorIds[$authorId] = $authorId;
                    }
                }
            }

            $storedPrice = $storedByItemAndField[$itemId][$priceFieldId] ?? null;
            $values[$itemId] = [
                'authorIds' => array_values($authorIds),
                'authorNames' => [],
                'price' => $storedPrice instanceof ExtraFieldValues
                    ? trim((string) $storedPrice->getFieldValue())
                    : '',
            ];
        }

        $allUserIds = array_values($candidateAuthorIds + $assignedAuthorIds);
        $usersById = [];
        if ([] !== $allUserIds) {
            /** @var User[] $users */
            $users = $this->entityManager->getRepository(User::class)->createQueryBuilder('user')
                ->andWhere('user.id IN (:userIds)')
                ->setParameter('userIds', $allUserIds, ArrayParameterType::INTEGER)
                ->getQuery()
                ->getResult()
            ;
            foreach ($users as $user) {
                $userId = (int) $user->getId();
                $label = trim($user->getFullName());
                $usersById[$userId] = '' !== $label ? $label : (string) $user->getUsername();
            }
        }

        $authors = [];
        foreach ($candidateAuthorIds as $authorId) {
            if (!isset($usersById[$authorId])) {
                continue;
            }
            $authors[] = [
                'label' => $usersById[$authorId],
                'value' => $authorId,
            ];
        }
        usort(
            $authors,
            static fn (array $left, array $right): int => strcasecmp(
                (string) $left['label'],
                (string) $right['label'],
            ),
        );

        foreach ($values as $itemId => $itemValue) {
            $storedAuthorIds = array_map(static fn (mixed $authorId): int => (int) $authorId, $itemValue['authorIds']);
            $values[$itemId]['authorNames'] = array_values(array_filter(array_map(
                static fn (int $authorId): ?string => $usersById[$authorId] ?? null,
                $storedAuthorIds,
            )));
        }

        $result['authors'] = $authors;
        $result['values'] = $values;

        return $result;
    }

    private function itemExtraFieldAllowed(ExtraField $field): bool
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        return !\in_array($field->getVariable(), ['authors', 'authorlp', 'authorlpitem', 'price'], true);
    }

    private function normalizeResourceType(string $itemType): string
    {
        return match ($itemType) {
            'document', 'video', 'quiz', 'hotpotatoes', 'link', 'student_publication', 'forum', 'thread', 'survey', 'toolbox' => $itemType,
            CLpItem::TYPE_MANUAL_VALIDATION => 'document',
            default => '',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCertificate(CLp $lp, Course $course, ?Session $session, ?CGroup $group): array
    {
        $finalItem = $this->lpItemRepository->createQueryBuilder('item')
            ->andWhere('item.lp = :lpId')
            ->andWhere('item.itemType = :itemType')
            ->setParameter('lpId', (int) $lp->getIid())
            ->setParameter('itemType', 'final_item')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        $documentId = 0;
        $content = self::DEFAULT_FINAL_ITEM_CONTENT;
        $title = '';
        $itemId = 0;
        $gradebookCategoryId = null;

        if ($finalItem instanceof CLpItem) {
            $itemId = (int) $finalItem->getIid();
            $title = $this->plainTitle($finalItem->getTitle());
            $documentId = (int) $finalItem->getPath();
            $storedRef = trim($finalItem->getRef());
            if ('' !== $storedRef && ctype_digit($storedRef)) {
                $gradebookCategoryId = (int) $storedRef;
            }

            $document = $this->documentRepository->find($documentId);
            if ($document instanceof CDocument
                && $this->getContextResourceLink($document, $course, $session, $group) instanceof ResourceLink
            ) {
                $savedContent = $this->getDocumentContent($document);
                if ('' !== trim($savedContent)) {
                    $content = $savedContent;
                }
            }
        }

        $categories = $this->gradebookLinkManager->getCategoryOptions($course, $session);

        return [
            'exists' => $finalItem instanceof CLpItem,
            'itemId' => $itemId,
            'documentId' => $documentId,
            'title' => $title,
            'content' => $content,
            'defaultContent' => self::DEFAULT_FINAL_ITEM_CONTENT,
            'gradebookCategoryId' => $gradebookCategoryId,
            'gradebookCategories' => $categories,
        ];
    }

    /**
     * @param CDocument[] $documents
     *
     * @return array<string, mixed>
     */
    private function buildResources(
        Course $course,
        ?Session $session,
        ?CGroup $group,
        array $documents,
        bool $includeLaunchUrls,
    ): array {
        $audioRows = [];
        $documentRows = [];
        $videoRows = [];
        $hotPotatoesRows = [];
        $folderRows = [];
        foreach ($documents as $resource) {
            if (!$resource instanceof CDocument) {
                continue;
            }

            $fileType = strtolower(trim($resource->getFiletype()));
            if (HotPotatoesArchiveService::isHotPotatoesDocument($resource)) {
                foreach (HotPotatoesEntrypoints::forDocument($resource) as $entrypoint) {
                    $row = $this->resourceRow(
                        $resource,
                        'hotpotatoes',
                        $course,
                        $session,
                        $group,
                        $includeLaunchUrls,
                    );
                    $row['entrypoint'] = $entrypoint;
                    $row['title'] .= ' — '.$entrypoint;
                    if ($includeLaunchUrls && '' !== ($row['launchUrl'] ?? '')) {
                        $row['launchUrl'] .= '&entrypoint='.rawurlencode($entrypoint);
                    }
                    $hotPotatoesRows[] = $row;
                }

                continue;
            }
            $row = $this->resourceRow($resource, 'document', $course, $session, $group, $includeLaunchUrls);
            $resourceNode = $resource->getResourceNode();
            $row['fileType'] = $fileType;
            $row['isFolder'] = 'folder' === $fileType;
            $row['canAdd'] = 'folder' !== $fileType;
            $row['resourceNodeId'] = (int) ($resourceNode?->getId() ?? 0);
            $row['parentResourceNodeId'] = (int) ($resourceNode?->getParent()?->getId() ?? 0);
            $row['path'] = (string) ($resourceNode?->getPath() ?? '');
            $row['children'] = [];

            if ($this->isAudioDocument($resource)) {
                $resourceFile = $resourceNode?->getFirstResourceFile();
                $audioRow = $row;
                $audioRow['audioUrl'] = $this->buildDocumentResourceUrl($resource, $course, $session, $group);
                $audioRow['mimeType'] = strtolower(trim((string) $resourceFile?->getMimeType()));
                $audioRow['originalName'] = (string) ($resourceFile?->getOriginalName() ?? '');
                $audioRows[] = $audioRow;
            }

            if ('folder' === $fileType) {
                $folderRows[] = $row;

                continue;
            }

            if ('video' === $fileType) {
                $row['resourceType'] = 'video';
                $videoRows[] = $row;

                continue;
            }

            if (\in_array($fileType, ['file', 'html', 'link'], true)) {
                $documentRows[] = $row;
            }
        }

        $showInvisibleExercises = $this->settingEnabled('lp.show_invisible_exercise_in_lp_toc')
            || $this->settingEnabled('lp.show_invisible_exercise_in_lp_list');
        $tests = [];
        foreach ($this->findContextResources(CQuiz::class, $course, $session, $group) as $resource) {
            if (!$resource instanceof CQuiz) {
                continue;
            }

            $visible = $resource->isVisible($course, $session);
            if (!$visible && !$showInvisibleExercises) {
                continue;
            }

            $row = $this->resourceRow($resource, 'quiz', $course, $session, $group, $includeLaunchUrls);
            $row['visible'] = $visible;
            $tests[] = $row;
        }

        $linkGroups = [];
        foreach ($this->findContextResources(CLink::class, $course, $session, $group) as $resource) {
            if (!$resource instanceof CLink || !$resource->isVisible($course, $session)) {
                continue;
            }

            $category = $resource->getCategory();
            $categoryId = (int) ($category?->getIid() ?? 0);
            if (!isset($linkGroups[$categoryId])) {
                $linkGroups[$categoryId] = [
                    'id' => 'link-category-'.$categoryId,
                    'title' => null === $category ? '' : $this->plainTitle($category->getTitle()),
                    'titleKey' => null === $category ? 'Uncategorized' : '',
                    'resourceType' => 'link_category',
                    'isFolder' => true,
                    'canAdd' => false,
                    'children' => [],
                ];
            }

            $row = $this->resourceRow($resource, 'link', $course, $session, $group, $includeLaunchUrls);
            $linkGroups[$categoryId]['children'][] = $row;
        }

        $assignments = [];
        foreach ($this->findContextResources(CStudentPublication::class, $course, $session, $group) as $resource) {
            if (!$resource instanceof CStudentPublication || 'folder' !== $resource->getFiletype()) {
                continue;
            }
            $assignments[] = $this->resourceRow(
                $resource,
                'student_publication',
                $course,
                $session,
                $group,
                $includeLaunchUrls,
            );
        }

        $forumRows = [];
        $forumsById = [];
        foreach ($this->findContextResources(CForum::class, $course, $session, $group) as $resource) {
            if (!$resource instanceof CForum || !$resource->isVisible($course, $session)) {
                continue;
            }
            $row = $this->resourceRow($resource, 'forum', $course, $session, $group, $includeLaunchUrls);
            $row['threads'] = [];
            $forumsById[(int) $resource->getIid()] = \count($forumRows);
            $forumRows[] = $row;
        }

        foreach ($this->findContextResources(CForumThread::class, $course, $session, $group) as $resource) {
            if (!$resource instanceof CForumThread || !$resource->getForum() instanceof CForum) {
                continue;
            }
            $forumId = (int) $resource->getForum()->getIid();
            if (!isset($forumsById[$forumId])) {
                continue;
            }
            $threadRow = $this->resourceRow($resource, 'thread', $course, $session, $group, $includeLaunchUrls);
            $threadRow['forumId'] = $forumId;
            $forumRows[$forumsById[$forumId]]['threads'][] = $threadRow;
        }

        $surveys = [];
        foreach ($this->findContextResources(CSurvey::class, $course, $session, $group) as $resource) {
            if (!$resource instanceof CSurvey) {
                continue;
            }
            $row = $this->resourceRow($resource, 'survey', $course, $session, $group, $includeLaunchUrls);
            $row['questionCount'] = $resource->getQuestions()->count();
            $row['canAdd'] = $row['questionCount'] > 0;
            $surveys[] = $row;
        }

        $toolboxItems = [];
        if ($this->aiFeatureAccessHelper->isToolboxEnabledForCourse((int) $course->getId())) {
            foreach ($this->findContextResources(CToolbox::class, $course, $session, $group) as $resource) {
                if (!$resource instanceof CToolbox) {
                    continue;
                }

                $link = $this->getContextResourceLink($resource, $course, $session, $group);
                $version = $resource->getCurrentVersionEntity();
                $published = $link instanceof ResourceLink
                    && ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility();
                $ready = null !== $version
                    && $version->hasGeneratedSource()
                    && $version->getLearningPath() instanceof CLp;
                $row = $this->resourceRow($resource, 'toolbox', $course, $session, $group, false);
                $row['visible'] = $published;
                $row['canAdd'] = $ready;
                $toolboxItems[] = $row;
            }
        }

        return [
            'documents' => [
                'files' => $this->buildNestedResources([...$folderRows, ...$documentRows]),
                'videos' => $this->pruneEmptyResourceFolders(
                    $this->buildNestedResources([...$folderRows, ...$videoRows]),
                ),
            ],
            'audio' => ['items' => $audioRows],
            'tests' => ['items' => $tests],
            'hotpotatoes' => ['items' => $hotPotatoesRows],
            'links' => ['items' => array_values($linkGroups)],
            'assignments' => ['items' => $assignments],
            'forums' => ['items' => $forumRows],
            'sections' => ['items' => []],
            'surveys' => ['items' => $surveys],
            'toolbox' => ['items' => $toolboxItems],
            'certificate' => ['items' => []],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildNestedResources(array $rows): array
    {
        $rowsByNode = [];
        foreach (array_keys($rows) as $index) {
            $rows[$index]['children'] = [];
            $resourceNodeId = (int) ($rows[$index]['resourceNodeId'] ?? 0);
            if ($resourceNodeId > 0) {
                $rowsByNode[$resourceNodeId] = &$rows[$index];
            }
        }

        $tree = [];
        foreach (array_keys($rows) as $index) {
            $parentResourceNodeId = (int) ($rows[$index]['parentResourceNodeId'] ?? 0);
            if ($parentResourceNodeId > 0 && isset($rowsByNode[$parentResourceNodeId])) {
                $rowsByNode[$parentResourceNodeId]['children'][] = &$rows[$index];

                continue;
            }

            $tree[] = &$rows[$index];
        }

        return $tree;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function pruneEmptyResourceFolders(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $children = $item['children'] ?? [];
            $item['children'] = \is_array($children) ? $this->pruneEmptyResourceFolders($children) : [];

            if (($item['isFolder'] ?? false) && [] === $item['children']) {
                continue;
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @return CDocument[]
     */
    private function findContextDocuments(Course $course, ?Session $session, ?CGroup $group): array
    {
        $documents = [];
        foreach ($this->findContextResources(CDocument::class, $course, $session, $group) as $resource) {
            if ($resource instanceof CDocument) {
                $documents[] = $resource;
            }
        }

        return $documents;
    }

    /**
     * @param class-string<AbstractResource> $resourceClass
     *
     * @return AbstractResource[]
     */
    private function findContextResources(
        string $resourceClass,
        Course $course,
        ?Session $session,
        ?CGroup $group,
    ): array {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT resource')
            ->from($resourceClass, 'resource')
            ->innerJoin('resource.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->setParameter('courseId', (int) $course->getId())
            ->orderBy('resource.title', 'ASC')
        ;

        if ($session instanceof Session) {
            $queryBuilder
                ->andWhere('(IDENTITY(links.session) = :sessionId OR links.session IS NULL)')
                ->setParameter('sessionId', (int) $session->getId())
            ;
        } else {
            $queryBuilder->andWhere('links.session IS NULL');
        }

        if ($group instanceof CGroup) {
            $queryBuilder
                ->andWhere('IDENTITY(links.group) = :groupId')
                ->setParameter('groupId', (int) $group->getIid())
            ;
        } else {
            $queryBuilder->andWhere('links.group IS NULL');
        }

        /** @var AbstractResource[] $resources */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceRow(
        AbstractResource $resource,
        string $resourceType,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        bool $includeLaunchUrls,
    ): array {
        $id = match (true) {
            $resource instanceof CDocument,
            $resource instanceof CQuiz,
            $resource instanceof CLink,
            $resource instanceof CStudentPublication,
            $resource instanceof CForum,
            $resource instanceof CForumThread,
            $resource instanceof CSurvey,
            $resource instanceof CToolbox => (int) $resource->getIid(),
            default => 0,
        };
        $title = match (true) {
            $resource instanceof CDocument,
            $resource instanceof CQuiz,
            $resource instanceof CLink,
            $resource instanceof CStudentPublication,
            $resource instanceof CForum,
            $resource instanceof CForumThread,
            $resource instanceof CSurvey,
            $resource instanceof CToolbox => $resource->getTitle(),
            default => '',
        };

        $row = [
            'id' => $id,
            'title' => $this->plainTitle($title),
            'resourceType' => $resourceType,
            'canAdd' => true,
        ];

        if ($includeLaunchUrls) {
            $row['launchUrl'] = $this->buildResourceLaunchUrl($resource, $resourceType, $course, $session, $group);
        }

        return $row;
    }

    private function buildResourceLaunchUrl(
        AbstractResource $resource,
        string $resourceType,
        Course $course,
        ?Session $session,
        ?CGroup $group,
    ): string {
        if ($resource instanceof CDocument && 'hotpotatoes' === $resourceType) {
            $nodeId = (int) ($course->getResourceNode()?->getId() ?? 0);
            if ($nodeId <= 0) {
                return '';
            }

            return $this->appendQuery(
                '/resources/exercise/'.$nodeId.'/hotpotatoes/'.$resource->getIid(),
                ['cid' => (int) $course->getId(), 'sid' => $session?->getId() ?? 0, 'gid' => $group?->getIid() ?? 0],
            );
        }

        if ($resource instanceof CDocument && \in_array($resourceType, ['document', 'video'], true)) {
            return $this->buildDocumentResourceUrl($resource, $course, $session, $group, true);
        }

        $resourceId = match (true) {
            $resource instanceof CQuiz,
            $resource instanceof CLink,
            $resource instanceof CStudentPublication,
            $resource instanceof CForum,
            $resource instanceof CForumThread,
            $resource instanceof CSurvey => (int) $resource->getIid(),
            default => 0,
        };
        if ($resourceId <= 0) {
            return '';
        }

        $params = [
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'gid' => (int) ($group?->getIid() ?? 0),
            'origin' => 'learnpath',
            'lp_init' => 1,
            'embedded' => 1,
        ];
        $courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);

        if ($resource instanceof CQuiz && 'quiz' === $resourceType && $courseNodeId > 0) {
            return $this->appendQuery(
                '/resources/exercise/'.$courseNodeId.'/'.$resourceId.'/player',
                $params,
            );
        }

        if ($resource instanceof CLink && 'link' === $resourceType) {
            $params['link_id'] = $resourceId;

            return $this->appendQuery('/main/link/link_goto.php', $params);
        }

        if ($resource instanceof CStudentPublication && 'student_publication' === $resourceType) {
            $assignmentNodeId = (int) ($resource->getResourceNode()?->getId() ?? 0);
            if ($assignmentNodeId <= 0) {
                return '';
            }

            return $this->appendQuery(
                '/resources/assignment/'.$assignmentNodeId.'/submission/'.$resourceId,
                $params,
            );
        }

        if ($resource instanceof CForum && 'forum' === $resourceType && $courseNodeId > 0) {
            return $this->appendQuery(
                '/resources/forum/'.$courseNodeId.'/forum/'.$resourceId,
                $params,
            );
        }

        if ($resource instanceof CForumThread && 'thread' === $resourceType && $courseNodeId > 0) {
            $forumId = (int) ($resource->getForum()?->getIid() ?? 0);
            if ($forumId <= 0) {
                return '';
            }

            return $this->appendQuery(
                '/resources/forum/'.$courseNodeId.'/forum/'.$forumId.'/thread/'.$resourceId,
                $params,
            );
        }

        if ($resource instanceof CSurvey && 'survey' === $resourceType && $courseNodeId > 0) {
            $params['invitationCode'] = 'auto';

            return $this->appendQuery(
                '/resources/survey/'.$courseNodeId.'/'.$resourceId.'/answer',
                $params,
            );
        }

        return '';
    }

    /**
     * @param array<string, int|string> $params
     */
    private function appendQuery(string $path, array $params): string
    {
        return $path.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return string[]
     */
    private function getAudioDocumentReferences(CDocument $document): array
    {
        $resourceNode = $document->getResourceNode();
        $resourceFile = $resourceNode?->getFirstResourceFile();
        $references = [];

        $nodePath = trim((string) $resourceNode?->getPath());
        if ('' !== $nodePath) {
            $references[] = $nodePath;
        }

        $fullPath = str_replace('\\', '/', trim($document->getFullPath()));
        $segments = array_values(array_filter(explode('/', trim($fullPath, '/')), static fn (string $part): bool => '' !== $part));
        foreach (array_keys($segments) as $index) {
            $relativePath = implode('/', \array_slice($segments, $index));
            $references[] = $relativePath;
            $references[] = '/'.$relativePath;
            $references[] = 'document/'.$relativePath;
        }

        $originalName = trim((string) $resourceFile?->getOriginalName());
        if ('' !== $originalName) {
            $references[] = $originalName;
            $references[] = '/audio/'.$originalName;
            $references[] = 'audio/'.$originalName;
        }

        return array_values(array_unique(array_filter(
            array_map($this->normalizeAudioReference(...), $references),
            static fn (string $reference): bool => '' !== $reference,
        )));
    }

    private function normalizeAudioReference(string $reference): string
    {
        return strtolower(trim(str_replace('\\', '/', $reference)));
    }

    private function isAudioDocument(CDocument $document): bool
    {
        $resourceFile = $document->getResourceNode()?->getFirstResourceFile();
        if (null === $resourceFile) {
            return false;
        }

        $mimeType = strtolower(trim((string) $resourceFile->getMimeType()));
        if (str_starts_with($mimeType, 'audio/')) {
            return true;
        }

        $originalName = strtolower(trim((string) $resourceFile->getOriginalName()));
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return \in_array($extension, self::AUDIO_EXTENSIONS, true);
    }

    private function buildDocumentResourceUrl(
        CDocument $document,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        bool $embedded = false,
    ): string {
        $resourceNode = $document->getResourceNode();
        if (null === $resourceNode || !$resourceNode->hasResourceFile()) {
            return '';
        }

        $params = [
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'gid' => (int) ($group?->getIid() ?? 0),
        ];
        if ($embedded) {
            $params['embedded'] = 1;
        }

        try {
            return $this->resourceNodeRepository->getResourceFileUrl($resourceNode, $params);
        } catch (FileNotFoundException) {
            return '';
        }
    }

    private function getDocumentContent(CDocument $document): string
    {
        $resourceNode = $document->getResourceNode();

        try {
            $content = (string) $this->documentRepository->getResourceFileContent($document);
        } catch (FileNotFoundException) {
            return (string) ($resourceNode?->getContent() ?? '');
        }

        if ('' !== trim($content)) {
            return $content;
        }

        return (string) ($resourceNode?->getContent() ?? '');
    }

    private function plainTitle(string $title): string
    {
        return trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5));
    }

    private function settingEnabled(string $name): bool
    {
        $value = $this->settingsManager->getSetting($name);

        return true === $value || 1 === $value || '1' === $value || 'true' === strtolower((string) $value);
    }
}
