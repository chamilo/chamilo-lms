<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Service\ExtraField\ItemExtraFields;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\HttpFoundation\Request;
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
        private ItemExtraFields $itemExtraFields,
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
        return $this->itemExtraFields->getDefinitions('work', $assignmentId);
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
        $this->itemExtraFields->saveValues('work', $assignmentId, $submitted);
    }

    /**
     * Saves the files sent as extra_<variable>, and removes the ones sent as extra_<variable>_remove.
     */
    public function saveFiles(int $assignmentId, Request $request): void
    {
        $this->itemExtraFields->saveFiles('work', $assignmentId, $request);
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
