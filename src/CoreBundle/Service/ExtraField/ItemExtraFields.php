<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\ExtraField;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Service\Admin\CourseCreationExtraFieldFormService;
use Chamilo\CoreBundle\Service\Admin\SessionCreationExtraFields;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField as LegacyExtraField;
use ExtraFieldValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The extra fields in the form of an item of any type ("work", "skill"...): their definitions, and how they are saved.
 */
final readonly class ItemExtraFields
{
    private const array FILE_TYPES = [ExtraField::FIELD_TYPE_FILE, ExtraField::FIELD_TYPE_FILE_IMAGE];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExtraFieldRepository $extraFieldRepository,
        private AssetRepository $assetRepository,
        private UserExtraFieldFormService $formService,
        private CourseCreationExtraFieldFormService $valueService,
        private SessionCreationExtraFields $fileService,
        private TranslatorInterface $translator,
    ) {}

    /**
     * The fields that are visible, with the values of the item, or their default ones for a new item.
     *
     * @return list<array<string, mixed>>
     */
    public function getDefinitions(string $itemType, ?int $itemId): array
    {
        $fields = [];
        foreach ($this->extraFieldRepository->getExtraFields((int) LegacyExtraField::getExtraFieldTypeFromString($itemType)) as $field) {
            $fields[$field->getVariable()] = $field;
        }
        if ([] === $fields) {
            return [];
        }

        $stored = null === $itemId ? [] : $this->getStoredValues($itemId, $fields);
        $definitions = [];
        foreach ($this->formService->buildDefinitions(array_keys($fields), $itemType) as $definition) {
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
     * Saves everything but the files. The caller owns the transaction.
     *
     * @param array<string, mixed> $submitted extra_<variable> => value
     */
    public function saveValues(string $itemType, int $itemId, array $submitted): void
    {
        $definitions = array_values(array_filter(
            $this->getDefinitions($itemType, $itemId),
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
                $this->removeStoredValue($itemId, $definition['id']);
                $values['extra_'.$definition['variable']] = '';
            }
        }

        (new ExtraFieldValue($itemType))->saveFieldValues(
            ['item_id' => $itemId] + $values,
            false,
            false,
            array_column($definitions, 'variable'),
        );
    }

    /**
     * Saves the files sent as extra_<variable>, and removes the ones sent as extra_<variable>_remove.
     */
    public function saveFiles(string $itemType, int $itemId, Request $request): void
    {
        $definitions = array_values(array_filter(
            $this->getDefinitions($itemType, $itemId),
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
        $this->fileService->persistFiles($itemId, $files, (int) LegacyExtraField::getExtraFieldTypeFromString($itemType));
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
    private function getStoredValues(int $itemId, array $fields): array
    {
        $ids = array_map(static fn (ExtraField $field): int => (int) $field->getId(), array_values($fields));
        $stored = [];
        foreach ($this->entityManager->getRepository(ExtraFieldValues::class)->findBy(['field' => $ids, 'itemId' => $itemId], ['id' => 'ASC']) as $value) {
            $stored[(int) $value->getField()->getId()] ??= $value;
        }
        foreach ($this->entityManager->getRepository(ExtraFieldRelTag::class)->findBy(['field' => $ids, 'itemId' => $itemId], ['id' => 'ASC']) as $relation) {
            $id = (int) $relation->getField()->getId();
            $tags = \is_array($stored[$id] ?? null) ? $stored[$id] : [];
            $stored[$id] = [...$tags, (string) $relation->getTag()?->getTag()];
        }

        return $stored;
    }

    private function removeStoredValue(int $itemId, int $fieldId): void
    {
        foreach ($this->entityManager->getRepository(ExtraFieldValues::class)->findBy(['field' => $fieldId, 'itemId' => $itemId]) as $value) {
            $this->entityManager->remove($value);
        }
        $this->entityManager->flush();
    }
}
