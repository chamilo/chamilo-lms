<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\ExtraField as CourseField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

use const FILTER_VALIDATE_INT;

/** Course-specific policy on top of the existing extra-field form serialization. */
final readonly class CourseCreationExtraFieldFormService
{
    public function __construct(
        private UserExtraFieldFormService $form,
        private TranslatorInterface $translator,
        private LanguageRepository $languages,
        private SettingsManager $settings,
        private EntityManagerInterface $em,
    ) {}

    /**
     * @return array{array<int, CourseField>, array<string, array<string, mixed>>}
     */
    public function courseMetadata(): array
    {
        $fields = $this->em->createQueryBuilder()
            ->select('f', 'o')
            ->from(CourseField::class, 'f')
            ->leftJoin('f.options', 'o')
            ->where('f.itemType = :type')
            ->setParameter('type', CourseField::COURSE_FIELD_TYPE)
            ->orderBy('f.fieldOrder', 'ASC')
            ->addOrderBy('f.id', 'ASC')
            ->addOrderBy('o.optionOrder', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->getQuery()->getResult()
        ;
        $entities = $metadata = [];
        foreach ($fields as $entity) {
            $entities[$entity->getId()] = $entity;
            $options = [];
            foreach ($entity->getOptions() as $option) {
                $options[] = [
                    'id' => $option->getId(),
                    'option_value' => $option->getValue(),
                    'display_text' => $option->getDisplayText(),
                ];
            }
            $metadata[$entity->getVariable()] = [
                'id' => $entity->getId(),
                'variable' => $entity->getVariable(),
                'value_type' => $entity->getValueType(),
                'display_text' => $entity->getDisplayText(),
                'helper_text' => $entity->getHelperText(),
                'default_value' => $entity->getDefaultValue(),
                'visible_to_self' => $entity->isVisibleToSelf(),
                'changeable' => $entity->isChangeable(),
                'options' => $options,
            ];
        }

        return [$entities, $metadata];
    }

    /**
     * @param array<string, mixed> $mapping
     *
     * @return array<string, mixed>
     */
    private function prefillValues(User $actor, array $mapping): array
    {
        $sources = array_values(array_unique(array_filter($mapping, 'is_string')));
        if ([] === $sources) {
            return [];
        }
        $fields = $this->em->getRepository(CourseField::class)->findBy([
            'itemType' => CourseField::USER_FIELD_TYPE,
            'variable' => $sources,
        ]);
        $result = $ids = [];
        foreach ($fields as $field) {
            $result[$field->getVariable()] = '';
            $ids[] = (int) $field->getId();
        }
        $rows = $this->em->getRepository(ExtraFieldValues::class)
            ->getByItemIdsAndFieldIds([(int) $actor->getId()], $ids, CourseField::USER_FIELD_TYPE)
        ;
        $seen = [];
        foreach ($rows as $row) {
            $field = $row->getField();
            $key = $field->getVariable();
            if (isset($seen[$key]) && $seen[$key] < $row->getId()) {
                continue;
            }
            $seen[$key] = $row->getId();
            $value = $row->getFieldValue() ?? '';
            $result[$key] = CourseField::FIELD_TYPE_SELECT_MULTIPLE === $field->getValueType() ? explode(';', $value) : $value;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(User $actor): array
    {
        $mandatory = $this->settings->getDecodedSetting('course.course_creation_form_set_extra_fields_mandatory');
        $required = \is_array($mandatory) && \is_array($mandatory['fields'] ?? null) ? $mandatory['fields'] : [];
        $prefill = $this->settings->getDecodedSetting('course.course_creation_user_course_extra_field_relation_to_prefill');
        $prefill = \is_array($prefill) && \is_array($prefill['fields'] ?? null) ? $prefill['fields'] : [];
        [, $metadata] = $this->courseMetadata();
        $metadata = array_filter($metadata, static fn (array $field): bool => $field['visible_to_self']);
        $values = $this->prefillValues($actor, array_intersect_key($prefill, $metadata));
        $definitions = [];
        foreach ($this->form->buildDefinitionsFromRows($metadata) as $field) {
            $variable = $field['variable'];
            $type = $field['valueType'];
            $field['id'] = $metadata[$variable]['id'];
            $field['required'] = CourseField::FIELD_TYPE_DIVIDER !== $type && \in_array($variable, $required, true);
            $field['readOnly'] = empty($metadata[$variable]['changeable']);
            $field = $this->withRadioDefaults($field);
            $value = $field['defaultValue'];
            if ('multiple_language' === $variable && CourseField::FIELD_TYPE_SELECT_MULTIPLE === $type
                && 'true' === $this->settings->getSetting('language.allow_course_multiple_languages', true)
            ) {
                $options = [];
                foreach ($this->languages->getAllAvailableToArray() as $locale => $name) {
                    $options[] = ['value' => $locale, 'label' => $name];
                }
                $field['options'] = $options;
            }
            if (isset($prefill[$variable]) && \is_string($prefill[$variable])
                && !\in_array($type, [CourseField::FIELD_TYPE_FILE, CourseField::FIELD_TYPE_FILE_IMAGE, CourseField::FIELD_TYPE_DIVIDER], true)
            ) {
                $source = $prefill[$variable];
                if (\array_key_exists($source, $values)) {
                    $value = $values[$source];
                }
            }
            $field['initialValue'] = $this->initialValue($type, $value, $field['options']);
            $definitions[] = $field;
        }

        return $definitions;
    }

    /**
     * Reuse the creation form's format rules without applying creation defaults or prefill to an existing course.
     *
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed>
     */
    public function normalizeForEdit(array $field, mixed $storedValue): array
    {
        $field = $this->withRadioDefaults($field);
        if ('multiple_language' === $field['variable'] && CourseField::FIELD_TYPE_SELECT_MULTIPLE === $field['valueType']
            && 'true' === $this->settings->getSetting('language.allow_course_multiple_languages', true)
        ) {
            $field['options'] = [];
            foreach ($this->languages->getAllAvailableToArray() as $locale => $name) {
                $field['options'][] = ['value' => $locale, 'label' => $name];
            }
        }
        $field['required'] = false;
        $field['initialValue'] = $this->initialValue($field['valueType'], $storedValue, $field['options']);

        return $field;
    }

    /**
     * Validate only visible fields; frozen fields are populated from the server, never from the client.
     *
     * @param list<array<string, mixed>> $definitions
     *
     * @return array{values: array<string, mixed>, errors: array<string, string>}
     */
    public function collect(Request $request, array $definitions): array
    {
        $submitted = $request->request->all();
        $params = [];
        $files = [];
        $errors = [];
        foreach ($definitions as $field) {
            $variable = $field['variable'];
            $type = $field['valueType'];
            $key = 'extra_'.$variable;
            if (CourseField::FIELD_TYPE_DIVIDER === $type) {
                continue;
            }
            if (\in_array($type, [CourseField::FIELD_TYPE_FILE, CourseField::FIELD_TYPE_FILE_IMAGE], true)) {
                $file = $field['readOnly'] ? null : $request->files->get($key);
                if ($file instanceof UploadedFile) {
                    $files[$key] = $file;
                } elseif (null !== $file || $field['required']) {
                    $errors[$variable] = $this->translator->trans('Required field');
                }

                continue;
            }
            $value = $field['readOnly'] ? $this->frozenValue($field, $key) : ($submitted[$key] ?? null);
            if (\in_array($type, [CourseField::FIELD_TYPE_GEOLOCALIZATION, CourseField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
                $coordinates = $field['readOnly'] ? ($field['initialValue'][1] ?? '') : ($submitted[$key.'_coordinates'] ?? '');
                if (!\is_string($coordinates) || ('' !== $coordinates && !preg_match('/^-?\d+(?:\.\d+)?,\s*-?\d+(?:\.\d+)?$/D', $coordinates))) {
                    $errors[$variable] = $this->translator->trans('Invalid format');

                    continue;
                }
                if ('' !== $coordinates) {
                    [$latitude, $longitude] = array_map('floatval', explode(',', $coordinates));
                    if (abs($latitude) > 90 || abs($longitude) > 180) {
                        $errors[$variable] = $this->translator->trans('Invalid format');

                        continue;
                    }
                    $params[$key.'_coordinates'] = $coordinates;
                    if (!$field['required'] && null === $value) {
                        $value = '';
                        $params[$key] = '';
                    }
                }
            }
            if ($this->emptyValue($value)) {
                if ($field['required']) {
                    $errors[$variable] = $this->translator->trans('Required field');
                }

                continue;
            }
            if (\is_string($value) && !\in_array($type, [CourseField::FIELD_TYPE_SELECT, CourseField::FIELD_TYPE_RADIO, CourseField::FIELD_TYPE_TIMEZONE], true)) {
                $value = UserExtraFieldFormService::sanitizePlainText($value);
            }
            if (CourseField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD === $type && \is_array($value) && \is_string($value[$key.'_second'] ?? null)) {
                $value[$key.'_second'] = UserExtraFieldFormService::sanitizePlainText($value[$key.'_second']);
            }
            if (!$this->validValue($field, $value, $key)) {
                $errors[$variable] = $this->translator->trans('Invalid format');

                continue;
            }
            if (CourseField::FIELD_TYPE_TAG === $type) {
                $value = array_values(array_unique(array_filter(array_map(UserExtraFieldFormService::sanitizePlainText(...), $value), static fn (string $tag): bool => '' !== $tag)));
            }
            if ($field['required'] && ($this->emptyValue($value) || (CourseField::FIELD_TYPE_CHECKBOX === $type && '0' === $value))) {
                $errors[$variable] = $this->translator->trans('Required field');

                continue;
            }
            // The legacy checkbox persistence uses a named on/off value even when options are configured.
            if (CourseField::FIELD_TYPE_CHECKBOX === $type && \is_array($value)) {
                $value = [] === $value ? '0' : '1';
            }
            $params[$key] = $value;
        }
        $filtered = new Request([], $params, [], [], $files);
        $errors += $this->form->validate($filtered, $definitions, true);
        if ([] !== $errors) {
            return ['values' => [], 'errors' => $errors];
        }
        ['extra' => $extra, 'files' => $extraFiles] = $this->form->collectValues($filtered, $definitions);

        return ['values' => array_merge($extra, $extraFiles), 'errors' => []];
    }

    /**
     * Match the legacy radio fallback without changing shared user forms.
     *
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed>
     */
    private function withRadioDefaults(array $field): array
    {
        if (CourseField::FIELD_TYPE_RADIO !== $field['valueType']) {
            return $field;
        }

        $options = $field['options'];
        $default = (string) ($field['defaultValue'] ?? '');
        if ([] === $options) {
            $options = [
                ['value' => '1', 'label' => $this->translator->trans('Yes')],
                ['value' => '0', 'label' => $this->translator->trans('No')],
            ];
            if ('' === $default) {
                $default = '0';
            }
        } else {
            $labels = [];
            foreach ($options as $option) {
                $labels['value:'.(string) $option['value']] = $option['label'];
            }
            if ('' === $default && 2 === \count($labels) && 'Yes' === ($labels['value:1'] ?? null) && 'No' === ($labels['value:0'] ?? null)) {
                $default = '0';
            }
        }

        $field['options'] = $options;
        $field['defaultValue'] = \in_array($default, array_map('strval', array_column($options, 'value')), true) ? $default : '';

        return $field;
    }

    private function initialValue(int $type, mixed $value, array $options): mixed
    {
        if (\in_array($type, [CourseField::FIELD_TYPE_FILE, CourseField::FIELD_TYPE_FILE_IMAGE], true)) {
            return '';
        }
        if (\in_array($type, [CourseField::FIELD_TYPE_SELECT_MULTIPLE, CourseField::FIELD_TYPE_TAG], true)
            || (CourseField::FIELD_TYPE_CHECKBOX === $type && [] !== $options)
        ) {
            return \is_array($value) ? array_map('strval', $value) : ('' === (string) $value ? [] : explode(';', (string) $value));
        }
        if (\in_array($type, [CourseField::FIELD_TYPE_DOUBLE_SELECT, CourseField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD, CourseField::FIELD_TYPE_TRIPLE_SELECT, CourseField::FIELD_TYPE_GEOLOCALIZATION, CourseField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
            return \is_array($value) ? array_values($value) : explode(CourseField::FIELD_TYPE_TRIPLE_SELECT === $type ? ';' : '::', (string) $value);
        }
        if (CourseField::FIELD_TYPE_DURATION === $type && ctype_digit((string) $value)) {
            $seconds = (int) $value;

            return \sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
        }

        return \is_scalar($value) ? (string) $value : '';
    }

    private function frozenValue(array $field, string $key): mixed
    {
        $value = $field['initialValue'];
        if (\in_array($field['valueType'], [CourseField::FIELD_TYPE_DOUBLE_SELECT, CourseField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD, CourseField::FIELD_TYPE_TRIPLE_SELECT], true)) {
            $group = [$key => (string) ($value[0] ?? ''), $key.'_second' => (string) ($value[1] ?? '')];
            if (CourseField::FIELD_TYPE_TRIPLE_SELECT === $field['valueType']) {
                $group[$key.'_third'] = (string) ($value[2] ?? '');
            }

            return $group;
        }
        if (\in_array($field['valueType'], [CourseField::FIELD_TYPE_GEOLOCALIZATION, CourseField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
            return (string) ($value[0] ?? '');
        }

        return $value;
    }

    private function emptyValue(mixed $value): bool
    {
        if (\is_array($value)) {
            return [] === array_filter($value, fn (mixed $item): bool => !$this->emptyValue($item));
        }

        return null === $value || (\is_string($value) && '' === trim($value));
    }

    private function validValue(array $field, mixed $value, string $key): bool
    {
        $type = $field['valueType'];
        $options = $field['options'];
        if (\is_array($value)) {
            if (\count($value) > 500) {
                return false;
            }
            foreach ($value as $part) {
                if (!\is_string($part) || mb_strlen($part) > 4000 || str_contains($part, "\0")) {
                    return false;
                }
            }
            if (\in_array($type, [CourseField::FIELD_TYPE_SELECT_MULTIPLE, CourseField::FIELD_TYPE_CHECKBOX, CourseField::FIELD_TYPE_TAG], true)) {
                if (!array_is_list($value)) {
                    return false;
                }

                return CourseField::FIELD_TYPE_TAG === $type || [] === array_diff($value, array_column($options, 'value'));
            }
            if (!\in_array($type, [CourseField::FIELD_TYPE_DOUBLE_SELECT, CourseField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD, CourseField::FIELD_TYPE_TRIPLE_SELECT], true)) {
                return false;
            }
            $keys = CourseField::FIELD_TYPE_TRIPLE_SELECT === $type ? [$key, $key.'_second', $key.'_third'] : [$key, $key.'_second'];
            if ([] !== array_diff(array_keys($value), $keys)) {
                return false;
            }
            $parent = 0;
            foreach ($keys as $index => $partKey) {
                $part = $value[$partKey] ?? '';
                if (1 === $index && CourseField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD === $type) {
                    return !str_contains($part, '::') && (!$field['required'] || '' !== $part);
                }
                if ('' === $part) {
                    return !$field['required'] && [] === array_filter(\array_slice($value, $index), static fn (string $item): bool => '' !== $item);
                }
                $matching = array_filter($options, static fn (array $option): bool => (string) $option['id'] === $part && $option['parentId'] === $parent);
                if ([] === $matching) {
                    return false;
                }
                $parent = (int) $part;
            }

            return true;
        }
        if (!\is_string($value) || mb_strlen($value) > 16000 || str_contains($value, "\0")) {
            return false;
        }

        return match ($type) {
            CourseField::FIELD_TYPE_RADIO, CourseField::FIELD_TYPE_SELECT, CourseField::FIELD_TYPE_TIMEZONE => \in_array($value, array_map('strval', array_column($options, 'value')), true),
            CourseField::FIELD_TYPE_SELECT_MULTIPLE, CourseField::FIELD_TYPE_TAG, CourseField::FIELD_TYPE_DOUBLE_SELECT, CourseField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD, CourseField::FIELD_TYPE_TRIPLE_SELECT => false,
            CourseField::FIELD_TYPE_CHECKBOX => [] === $options && \in_array($value, ['0', '1'], true),
            CourseField::FIELD_TYPE_INTEGER => false !== filter_var($value, FILTER_VALIDATE_INT),
            CourseField::FIELD_TYPE_FLOAT => is_numeric($value) && is_finite((float) $value),
            CourseField::FIELD_TYPE_DATE => $this->validDate($value, 'Y-m-d'),
            CourseField::FIELD_TYPE_DATETIME => $this->validDate($value, 'Y-m-d H:i'),
            CourseField::FIELD_TYPE_VIDEO_URL, CourseField::FIELD_TYPE_SOCIAL_PROFILE => !preg_match('/^[a-z][a-z0-9+.-]*:/i', preg_replace('/[\x00-\x20\x7f]/', '', $value) ?? $value) || (bool) preg_match('#^https?://#i', $value),
            default => true,
        };
    }

    private function validDate(string $value, string $format): bool
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value);

        return false !== $date && $date->format($format) === $value;
    }
}
