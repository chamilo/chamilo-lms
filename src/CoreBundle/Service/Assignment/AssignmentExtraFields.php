<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Service\Admin\CourseCreationExtraFieldFormService;
use Chamilo\CoreBundle\Service\Admin\SessionCreationExtraFields;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use ExtraFieldValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The extra fields of the assignments (type "work"): the ones of the form, and what the page of an assignment shows.
 */
final readonly class AssignmentExtraFields
{
    private const array FILE_TYPES = [ExtraField::FIELD_TYPE_FILE, ExtraField::FIELD_TYPE_FILE_IMAGE];

    private const array CASCADE_TYPES = [
        ExtraField::FIELD_TYPE_DOUBLE_SELECT,
        ExtraField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD,
        ExtraField::FIELD_TYPE_TRIPLE_SELECT,
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExtraFieldRepository $extraFieldRepository,
        private AssetRepository $assetRepository,
        private UserExtraFieldFormService $formService,
        private CourseCreationExtraFieldFormService $valueService,
        private SessionCreationExtraFields $fileService,
        private SettingsManager $settingsManager,
        private TranslatorInterface $translator,
    ) {}

    /**
     * The fields that are visible, with the values of the assignment, or their default ones for a new assignment.
     *
     * @return list<array<string, mixed>>
     */
    public function getDefinitions(?int $assignmentId): array
    {
        $fields = [];
        foreach ($this->extraFieldRepository->getExtraFields(ExtraField::WORK_FIELD_TYPE) as $field) {
            $fields[$field->getVariable()] = $field;
        }
        if ([] === $fields) {
            return [];
        }

        $stored = null === $assignmentId ? [] : $this->getStoredValues($assignmentId, $fields);
        $definitions = [];
        foreach ($this->formService->buildDefinitions(array_keys($fields), 'work') as $definition) {
            $field = $fields[$definition['variable']];
            $id = (int) $field->getId();
            $value = $stored[$id] ?? null;
            $asset = $value instanceof ExtraFieldValues ? $value->getAsset() : null;
            if ($value instanceof ExtraFieldValues) {
                $value = $value->getFieldValue();
            }

            $definition = $this->valueService->normalizeForEdit($definition, $value ?? $definition['defaultValue']);
            $definition['id'] = $id;
            $definition['readOnly'] = !$field->isChangeable();
            $definition['hasValue'] = null !== $value;
            if ('' !== $definition['helperText']) {
                $definition['helperText'] = $this->translator->trans($definition['helperText']);
            }
            if (\in_array($definition['valueType'], self::FILE_TYPES, true)) {
                $definition['hasValue'] = null !== $asset;
                $definition['initialValue'] = null === $asset ? '' : $this->assetRepository->getAssetUrl($asset);
                $definition['fileName'] = (string) ($asset?->getOriginalName() ?: $asset?->getTitle());
            }
            $definitions[] = $definition;
        }

        return $definitions;
    }

    /**
     * What is shown in the page of the assignment, and whether its files must be downloaded before submitting.
     *
     * @return array{items: list<array{variable: string, type: int, label: string, value: string, url: string|null}>, downloadFirst: bool}
     */
    public function getDisplay(int $assignmentId): array
    {
        $items = [];
        $hasFile = false;
        foreach ($this->getDefinitions($assignmentId) as $definition) {
            if (!$definition['hasValue']) {
                continue;
            }
            $isFile = \in_array($definition['valueType'], self::FILE_TYPES, true);
            $hasFile = $hasFile || ExtraField::FIELD_TYPE_FILE === $definition['valueType'];
            $value = $isFile ? $definition['fileName'] : $this->formatValue($definition);
            if ('' === $value) {
                continue;
            }
            $items[] = [
                'variable' => $definition['variable'],
                'type' => $definition['valueType'],
                'label' => $definition['displayText'],
                'value' => $value,
                'url' => $isFile ? $definition['initialValue'] : null,
            ];
        }

        return [
            'items' => $items,
            'downloadFirst' => $hasFile && 'true' === $this->settingsManager->getSetting('work.force_download_doc_before_upload_work', true),
        ];
    }

    /**
     * Saves everything but the files. The caller owns the transaction.
     *
     * @param array<string, mixed> $submitted extra_<variable> => value
     */
    public function saveValues(int $assignmentId, array $submitted): void
    {
        $definitions = array_values(array_filter(
            $this->getDefinitions($assignmentId),
            static fn (array $definition): bool => ExtraField::FIELD_TYPE_DIVIDER !== $definition['valueType']
                && !\in_array($definition['valueType'], self::FILE_TYPES, true),
        ));
        if ([] === $definitions) {
            return;
        }

        ['values' => $values, 'errors' => $errors] = $this->valueService->collect(new Request([], $submitted), $definitions);
        $this->assertNoErrors($errors, $definitions);

        // The writer keeps the stored date when it is left empty.
        foreach ($definitions as $definition) {
            if (\in_array($definition['valueType'], [ExtraField::FIELD_TYPE_DATE, ExtraField::FIELD_TYPE_DATETIME], true)
                && !isset($values['extra_'.$definition['variable']])
            ) {
                $this->removeStoredValue($assignmentId, $definition['id']);
                $values['extra_'.$definition['variable']] = '';
            }
        }

        (new ExtraFieldValue('work'))->saveFieldValues(
            ['item_id' => $assignmentId] + $values,
            false,
            false,
            array_column($definitions, 'variable'),
        );
    }

    /**
     * Saves the files sent as extra_<variable>, and removes the ones sent as extra_<variable>_remove.
     */
    public function saveFiles(int $assignmentId, Request $request): void
    {
        $definitions = array_values(array_filter(
            $this->getDefinitions($assignmentId),
            static fn (array $definition): bool => \in_array($definition['valueType'], self::FILE_TYPES, true)
                && !$definition['readOnly']
                && (
                    $request->files->has('extra_'.$definition['variable'])
                    || $request->request->has('extra_'.$definition['variable'].'_remove')
                ),
        ));
        if ([] === $definitions) {
            return;
        }

        ['files' => $files, 'errors' => $errors] = $this->fileService->collect($request, $definitions, null, true);
        $this->assertNoErrors($errors, $definitions);
        $this->fileService->persistFiles($assignmentId, $files, ExtraField::WORK_FIELD_TYPE);
    }

    public function hasFiles(int $assignmentId): bool
    {
        foreach ($this->getDefinitions($assignmentId) as $definition) {
            if ($definition['hasValue'] && \in_array($definition['valueType'], self::FILE_TYPES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string>      $errors
     * @param list<array<string, mixed>> $definitions
     */
    private function assertNoErrors(array $errors, array $definitions): void
    {
        if ([] === $errors) {
            return;
        }
        $labels = array_column($definitions, 'displayText', 'variable');
        $variable = (string) array_key_first($errors);

        throw new BadRequestHttpException(($labels[$variable] ?? $variable).': '.$this->translator->trans($errors[$variable]));
    }

    /**
     * @param array<string, ExtraField> $fields
     *
     * @return array<int, ExtraFieldValues|list<string>>
     */
    private function getStoredValues(int $assignmentId, array $fields): array
    {
        $ids = array_map(static fn (ExtraField $field): int => (int) $field->getId(), array_values($fields));
        $stored = [];
        foreach ($this->entityManager->getRepository(ExtraFieldValues::class)->findBy(['field' => $ids, 'itemId' => $assignmentId], ['id' => 'ASC']) as $value) {
            $stored[(int) $value->getField()->getId()] ??= $value;
        }
        foreach ($this->entityManager->getRepository(ExtraFieldRelTag::class)->findBy(['field' => $ids, 'itemId' => $assignmentId], ['id' => 'ASC']) as $relation) {
            $id = (int) $relation->getField()->getId();
            $tags = \is_array($stored[$id] ?? null) ? $stored[$id] : [];
            $stored[$id] = [...$tags, (string) $relation->getTag()?->getTag()];
        }

        return $stored;
    }

    private function removeStoredValue(int $assignmentId, int $fieldId): void
    {
        foreach ($this->entityManager->getRepository(ExtraFieldValues::class)->findBy(['field' => $fieldId, 'itemId' => $assignmentId]) as $value) {
            $this->entityManager->remove($value);
        }
        $this->entityManager->flush();
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function formatValue(array $definition): string
    {
        $type = $definition['valueType'];
        if (ExtraField::FIELD_TYPE_CHECKBOX === $type) {
            $value = $definition['initialValue'];

            return $this->translator->trans(\in_array('1', \is_array($value) ? $value : [$value], true) ? 'Yes' : 'No');
        }

        $labels = array_column($definition['options'], 'label', \in_array($type, self::CASCADE_TYPES, true) ? 'id' : 'value');
        $parts = array_map(
            static fn (mixed $part): string => (string) ($labels[$part] ?? $part),
            \is_array($definition['initialValue']) ? $definition['initialValue'] : [$definition['initialValue']],
        );

        return implode(', ', array_filter($parts, static fn (string $part): bool => '' !== $part));
    }
}
