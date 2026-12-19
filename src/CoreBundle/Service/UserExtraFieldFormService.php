<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service;

use ExtraField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * User extra fields as the Vue forms (admin "Add a user", public registration) need them: the field definitions
 * sent to ExtraFieldInput.vue, the server-side re-validation of the rules FormValidator attached to some field
 * types, and the conversion of the submitted payload into the array UserManager::create_user() and
 * ExtraFieldValue::saveFieldValues() expect.
 */
class UserExtraFieldFormService
{
    private const array MULTIPLE_VALUE_TYPES = [
        ExtraField::FIELD_TYPE_SELECT_MULTIPLE,
        ExtraField::FIELD_TYPE_CHECKBOX,
        ExtraField::FIELD_TYPE_TAG,
    ];

    private const array GROUPED_VALUE_TYPES = [
        ExtraField::FIELD_TYPE_DOUBLE_SELECT,
        ExtraField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD,
        ExtraField::FIELD_TYPE_TRIPLE_SELECT,
    ];

    private const array GEOLOCATION_VALUE_TYPES = [
        ExtraField::FIELD_TYPE_GEOLOCALIZATION,
        ExtraField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES,
    ];

    private const array FILE_VALUE_TYPES = [
        ExtraField::FIELD_TYPE_FILE_IMAGE,
        ExtraField::FIELD_TYPE_FILE,
    ];

    private const array ANONYMOUS_DOCUMENT_EXTENSIONS = ['pdf', 'txt', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp'];

    private const int ANONYMOUS_MAX_FILE_SIZE = 5 * 1024 * 1024;

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @param list<string>|null $variables when given, only these fields, in this order (unknown ones are skipped)
     *
     * @return list<array<string, mixed>>
     */
    public function buildDefinitions(?array $variables = null, string $itemType = 'user'): array
    {
        $extraField = new ExtraField($itemType);
        $fields = $extraField->get_all([], 'option_order');

        return $this->buildDefinitionsFromRows($fields, $variables);
    }

    /**
     * @param array<array<string, mixed>> $fields
     * @param list<string>|null           $variables
     *
     * @return list<array<string, mixed>>
     */
    public function buildDefinitionsFromRows(array $fields, ?array $variables = null): array
    {
        $hierarchicalTypes = self::GROUPED_VALUE_TYPES;

        $items = [];
        foreach ($fields as $field) {
            $valueType = (int) $field['value_type'];

            if (ExtraField::FIELD_TYPE_TIMEZONE === $valueType) {
                // FIELD_TYPE_TIMEZONE has no rows in extra_field_option at all --
                // the legacy page populates its <select> straight from PHP's own
                // DateTimeZone::listIdentifiers() (via api_get_timezones()), not
                // from stored options, so the normal loop below would otherwise
                // always leave it with zero choices.
                $options = [];
                foreach (array_keys(api_get_timezones()) as $timezone) {
                    if ('' === $timezone) {
                        continue;
                    }
                    $options[] = ['value' => $timezone, 'label' => $timezone];
                }
            } elseif (\in_array($valueType, $hierarchicalTypes, true)) {
                // Cascading selects: legacy chains options via option_value,
                // where '0' marks a top-level option and any other value is
                // the parent option's own id (see
                // ExtraField::extra_field_double_select_convert_array_to_ordered_array()
                // / tripleSelectConvertArrayToOrderedArray()). The submitted
                // value for each level is the option's id, not option_value,
                // so both are exposed and the frontend builds the tree itself
                // instead of porting the legacy AJAX cascade endpoint.
                $options = [];
                foreach ($field['options'] ?: [] as $option) {
                    $options[] = [
                        'id' => (int) $option['id'],
                        'parentId' => (int) $option['option_value'],
                        'label' => $option['display_text'],
                    ];
                }
            } else {
                $options = [];
                foreach ($field['options'] ?: [] as $option) {
                    $options[] = [
                        'value' => $option['option_value'],
                        'label' => $option['display_text'],
                    ];
                }
            }

            $items[(string) $field['variable']] = [
                'variable' => $field['variable'],
                'valueType' => $valueType,
                'displayText' => $field['display_text'],
                'helperText' => $field['helper_text'] ?? '',
                'defaultValue' => $field['default_value'] ?? '',
                'options' => $options,
            ];
        }

        if (null === $variables) {
            return array_values($items);
        }

        $selected = [];
        foreach ($variables as $variable) {
            if (isset($items[$variable])) {
                $selected[] = $items[$variable];
            }
        }

        return $selected;
    }

    /**
     * Server-side enforcement of the same rules FormValidator attaches to these
     * extra-field types (public/main/inc/lib/formvalidator/FormValidator.class.php
     * and the Rule/MobilePhoneNumber.php callback) -- the client already blocks
     * these live, but a request bypassing the SPA must not be able to store a
     * value the legacy form itself would have rejected.
     *
     * $restrictFiles is for forms an anonymous visitor can submit (self-registration): uploads are then limited to
     * a short allowlist of document/image types and to a size cap, as nobody vouches for the sender.
     *
     * @param list<array<string, mixed>> $definitions
     *
     * @return array<string, string> variable => translated error message
     */
    public function validate(Request $request, array $definitions, bool $restrictFiles = false): array
    {
        $payload = $request->request;
        $errors = [];
        // These all submit an ARRAY at this key -- grouped selects as
        // extra_<var>[extra_<var>]=..., and SELECT_MULTIPLE/CHECKBOX/TAG as
        // repeated extra_<var>[]=... entries. InputBag::get() throws
        // BadRequestException on a non-scalar value, so none of them may ever
        // reach it (confirmed live: any user with a real checkbox or tag value
        // -- i.e. basically every real user -- 500'd on save until this list
        // covered these three too, not just the grouped selects).
        $nonScalarValueTypes = [...self::GROUPED_VALUE_TYPES, ...self::MULTIPLE_VALUE_TYPES];

        foreach ($definitions as $field) {
            $key = 'extra_'.$field['variable'];

            if (\in_array($field['valueType'], $nonScalarValueTypes, true)) {
                continue;
            }

            if (\in_array($field['valueType'], self::FILE_VALUE_TYPES, true)) {
                $uploadedFile = $request->files->get($key);
                if ($uploadedFile instanceof UploadedFile) {
                    $error = $this->validateUploadedFile($uploadedFile, ExtraField::FIELD_TYPE_FILE_IMAGE === $field['valueType'], $restrictFiles);
                    if (null !== $error) {
                        $errors[$field['variable']] = $error;
                    }
                }

                continue;
            }

            if (!$payload->has($key)) {
                continue;
            }

            $value = trim((string) $payload->get($key));
            if ('' === $value) {
                continue;
            }

            $error = match ($field['valueType']) {
                ExtraField::FIELD_TYPE_MOBILE_PHONE_NUMBER => preg_match('/^\d{11}$/', self::filterMobilePhoneNumber($value))
                    ? null
                    : $this->translator->trans('Mobile phone number is incomplete or contains invalid characters'),
                ExtraField::FIELD_TYPE_LETTERS_ONLY => preg_match('/^[a-zA-ZñÑ]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters'),
                ExtraField::FIELD_TYPE_ALPHANUMERIC => preg_match('/^[a-zA-Z0-9ñÑ]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters (a-z) and numbers (0-9)'),
                ExtraField::FIELD_TYPE_LETTERS_SPACE => preg_match('/^[a-zA-ZñÑ\s]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters and spaces'),
                ExtraField::FIELD_TYPE_ALPHANUMERIC_SPACE => preg_match('/^[a-zA-Z0-9ñÑ\s]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters, numbers and spaces'),
                ExtraField::FIELD_TYPE_DURATION => preg_match('/^\d+:[0-5]?\d:[0-5]?\d$/', $value)
                    ? null
                    : $this->translator->trans('Invalid format'),
                default => null,
            };

            if (null !== $error) {
                $errors[$field['variable']] = $error;
            }
        }

        return $errors;
    }

    /**
     * Converts the submitted payload into the values to hand to UserManager::create_user() ("extra") and, once the
     * user id is known, to ExtraFieldValue::saveFieldValues() ("files" are merged in only for that second call:
     * create_user() already saves "extra" once, and a file saved twice would create two Asset rows).
     *
     * @param list<array<string, mixed>> $definitions
     *
     * @return array{extra: array<string, mixed>, files: array<string, array<string, mixed>>}
     */
    public function collectValues(Request $request, array $definitions): array
    {
        $payload = $request->request;
        $extra = [];
        $extraFiles = [];

        foreach ($definitions as $field) {
            $key = 'extra_'.$field['variable'];
            $valueType = $field['valueType'];

            if (ExtraField::FIELD_TYPE_DIVIDER === $valueType) {
                continue;
            }

            // FIELD_TYPE_TAG's values are submitted as an array too (one entry per chip the user committed):
            // only the array form creates one tag per entry.
            // A checkbox without options is a single on/off switch: the form posts "1" or "0", and
            // ExtraFieldValue::saveFieldValues() stores 1 only for the legacy [extra_<var> => 1] shape.
            if (ExtraField::FIELD_TYPE_CHECKBOX === $valueType && \is_scalar($payload->all()[$key] ?? null)) {
                $extra[$key] = '1' === (string) $payload->get($key) ? [$key => 1] : [];

                continue;
            }

            if (\in_array($valueType, self::MULTIPLE_VALUE_TYPES, true)) {
                $values = $payload->all($key);
                if ([] !== $values) {
                    $extra[$key] = $values;
                }

                continue;
            }

            if (\in_array($valueType, self::GEOLOCATION_VALUE_TYPES, true)) {
                if ($payload->has($key)) {
                    $extra[$key] = $payload->get($key);
                }
                $coordinatesKey = $key.'_coordinates';
                if ($payload->has($coordinatesKey)) {
                    $extra[$coordinatesKey] = $payload->get($coordinatesKey);
                }

                continue;
            }

            if (\in_array($valueType, self::GROUPED_VALUE_TYPES, true)) {
                $group = $payload->all($key);
                if ([] !== $group) {
                    $extra[$key] = $group;
                }

                continue;
            }

            if (\in_array($valueType, self::FILE_VALUE_TYPES, true)) {
                $uploadedFile = $request->files->get($key);
                if ($uploadedFile instanceof UploadedFile) {
                    $extraFiles[$key] = [
                        'name' => $uploadedFile->getClientOriginalName(),
                        'type' => $uploadedFile->getClientMimeType(),
                        'tmp_name' => $uploadedFile->getPathname(),
                        'error' => $uploadedFile->getError(),
                        'size' => $uploadedFile->getSize(),
                    ];
                }

                continue;
            }

            if (ExtraField::FIELD_TYPE_MOBILE_PHONE_NUMBER === $valueType && $payload->has($key)) {
                $extra[$key] = self::filterMobilePhoneNumber((string) $payload->get($key));

                continue;
            }

            if (ExtraField::FIELD_TYPE_DURATION === $valueType && $payload->has($key)) {
                $extra[$key] = self::durationToSeconds((string) $payload->get($key));

                continue;
            }

            if ($payload->has($key)) {
                $extra[$key] = $payload->get($key);
            }
        }

        return ['extra' => $extra, 'files' => $extraFiles];
    }

    private function validateUploadedFile(UploadedFile $file, bool $imageOnly, bool $restrict): ?string
    {
        if (!$file->isValid()) {
            return $this->translator->trans('The file is too large.');
        }

        $imageExtensions = ['jpg', 'jpeg', 'png', 'gif'];
        $extension = strtolower($file->getClientOriginalExtension());

        if ($imageOnly) {
            // The extension is client-supplied: the content must really be one of the allowed image formats too.
            if (!\in_array($extension, $imageExtensions, true)
                || !\in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/gif'], true)
            ) {
                return $this->translator->trans('Only PNG, JPG or GIF images allowed').' ('.implode(',', $imageExtensions).')';
            }
        } elseif ($restrict && !\in_array($extension, [...$imageExtensions, ...self::ANONYMOUS_DOCUMENT_EXTENSIONS], true)) {
            return $this->translator->trans('This file type is not allowed.');
        }

        if ($restrict && (int) $file->getSize() > self::ANONYMOUS_MAX_FILE_SIZE) {
            return $this->translator->trans('The file is too large.');
        }

        return null;
    }

    public static function sanitizePlainText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('#<\s*(script|style)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $value) ?? $value;
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;

        return trim($value);
    }

    /**
     * Mirrors FormValidator's mobile_phone_number_filter(): strips '+', '(', ')'
     * and left-trims leading zeros, before the exactly-11-digits rule is checked.
     */
    public static function filterMobilePhoneNumber(string $value): string
    {
        return ltrim(str_replace(['+', '(', ')'], '', $value), '0');
    }

    /**
     * Mirrors the inline QuickForm filter ExtraField::addElements() attaches to
     * FIELD_TYPE_DURATION: "hh:mm:ss" text converted to a raw integer-seconds
     * string (or '0' when the text doesn't match, same as the legacy filter).
     */
    public static function durationToSeconds(string $value): string
    {
        if (!preg_match('/^(\d+):([0-5]?\d):([0-5]?\d)$/', $value, $matches)) {
            return '0';
        }

        return (string) ((int) $matches[1] * 3600 + (int) $matches[2] * 60 + (int) $matches[3]);
    }
}
