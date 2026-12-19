<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField;
use ExtraFieldValue;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Existing course values, not the creation form's defaults or user-prefill values. */
final readonly class CourseEditExtraFieldFormService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserExtraFieldFormService $form,
        private CourseCreationExtraFieldFormService $validation,
        private AssetRepository $assets,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(int $courseId): array
    {
        $metadata = [];
        foreach ((new ExtraField('course'))->get_all([], 'option_order') as $field) {
            // The legacy administrative editor uses adminPermissions=true.
            $metadata[$field['variable']] = $field;
        }
        $definitions = [];
        foreach ($this->form->buildDefinitions(array_keys($metadata), 'course') as $field) {
            $variable = $field['variable'];
            $id = (int) $metadata[$variable]['id'];
            $type = $field['valueType'];
            $stored = '';
            $fileExists = false;
            $multipleRows = false;
            $rows = [];
            $isFile = self::isFile($type);
            if (ExtraField::FIELD_TYPE_TAG === $type) {
                $stored = [];
                foreach ($this->em->getRepository(ExtraFieldRelTag::class)->findBy(['field' => $id, 'itemId' => $courseId]) as $relation) {
                    $tag = $relation->getTag();
                    if (null !== $tag) {
                        $stored[] = $tag->getTag();
                    }
                }
                sort($stored);
            } else {
                $rows = $this->rows($id, $courseId);
                $multipleRows = \count($rows) > 1;
                if ([] !== $rows) {
                    $stored = $rows[0]->getFieldValue() ?? '';
                    $fileExists = null !== $rows[0]->getAsset();
                }
            }
            $field = $this->validation->normalizeForEdit($field, $stored);
            $field['id'] = $id;
            $field['fileExists'] = $fileExists;
            // The legacy writer cannot unambiguously edit historical duplicate rows or option checkboxes.
            $reason = null;
            if ($multipleRows) {
                $reason = 'duplicate_rows';
            } elseif (ExtraField::FIELD_TYPE_CHECKBOX === $type && [] !== $field['options']) {
                $reason = 'checkbox_options';
            }
            if ($isFile) {
                $asset = [] !== $rows ? $rows[0]->getAsset() : null;
                $url = null !== $asset ? (string) $this->assets->getAssetUrl($asset) : '';
                // Use only local asset URLs, as the scheduled-announcement attachment reader does.
                if (null !== $asset && (!str_starts_with($url, '/') || str_starts_with($url, '//') || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url))) {
                    $reason ??= 'asset_url';
                    $url = '';
                }
                $field['initialValue'] = $url;
                // Compare stable database identifiers, not a generated asset URL or the legacy "1" marker.
                $field['fileRevision'] = $this->fileRevision($rows);
            }
            if (ExtraField::FIELD_TYPE_SELECT_MULTIPLE === $type && [] === $field['options']) {
                $reason ??= 'missing_options';
            }
            if (\in_array($type, [ExtraField::FIELD_TYPE_RADIO, ExtraField::FIELD_TYPE_SELECT, ExtraField::FIELD_TYPE_TIMEZONE], true)
                && '' !== $field['initialValue'] && !\in_array($field['initialValue'], array_map('strval', array_column($field['options'], 'value')), true)
            ) {
                $reason ??= 'unknown_option';
            }
            if (ExtraField::FIELD_TYPE_SELECT_MULTIPLE === $type && [] !== array_diff($field['initialValue'], array_column($field['options'], 'value'))) {
                $reason ??= 'unknown_option';
            }
            $field['readOnly'] = null !== $reason;
            $field['readOnlyReason'] = $reason;
            $definitions[] = $field;
        }

        return $definitions;
    }

    /**
     * The caller owns the transaction. Only fields explicitly included in the request may be written.
     *
     * @param list<string>         $variables
     * @param array<string, mixed> $original
     *
     * @return array<string, string>
     */
    public function save(int $courseId, Request $request, array $variables, array $original): array
    {
        if ([] === $variables || \count($variables) > 500 || !array_is_list($variables) || \count($variables) !== \count(array_unique($variables))) {
            throw new InvalidArgumentException('Invalid format');
        }
        $definitions = array_column($this->definitions($courseId), null, 'variable');
        $selected = [];
        $keys = ['changed_fields', 'original'];
        $fileKeys = [];
        $fileDefinitions = [];
        $removeFiles = [];
        $submitted = $request->request->all();
        $uploads = $request->files->all();
        foreach ($variables as $variable) {
            $field = $definitions[$variable] ?? null;
            if (!\is_array($field) || $field['readOnly'] || ExtraField::FIELD_TYPE_DIVIDER === $field['valueType']) {
                throw new InvalidArgumentException('Invalid format');
            }
            $revision = $field['fileRevision'] ?? $field['initialValue'];
            if (!\array_key_exists($variable, $original) || $revision !== $original[$variable]) {
                throw new ConflictHttpException('The course was modified. Reload the page before saving.');
            }
            $selected[] = $field;
            $key = 'extra_'.$variable;
            if (self::isFile($field['valueType'])) {
                $fileKeys[] = $key;
                $keys[] = $key.'_remove';
                $fileDefinitions[] = $field;
                $remove = $submitted[$key.'_remove'] ?? null;
                $file = $uploads[$key] ?? null;
                if ('1' === $remove && null === $file) {
                    $removeFiles[] = $variable;
                } elseif (null !== $remove || !$file instanceof UploadedFile) {
                    throw new InvalidArgumentException('Invalid format');
                }
            } else {
                $keys[] = $key;
            }
            if (\in_array($field['valueType'], [ExtraField::FIELD_TYPE_GEOLOCALIZATION, ExtraField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
                $keys[] = 'extra_'.$variable.'_coordinates';
            }
        }
        if ([] !== array_diff(array_keys($submitted), $keys) || [] !== array_diff(array_keys($uploads), $fileKeys)) {
            throw new InvalidArgumentException('Invalid format');
        }
        // Reuse the existing restricted upload policy: document/image extensions and a 5 MiB limit.
        $errors = $this->form->validate($request, $fileDefinitions, true);
        if ([] !== $errors) {
            return $errors;
        }
        foreach ($uploads as $file) {
            if (!$file instanceof UploadedFile || !$this->safeFileContent($file)) {
                throw new InvalidArgumentException('Invalid format');
            }
        }
        ['values' => $params, 'errors' => $errors] = $this->validation->collect($request, $selected);
        if ([] !== $errors) {
            return $errors;
        }
        $params['item_id'] = $courseId;
        $saveFields = [];
        $previousFiles = [];
        foreach ($selected as $field) {
            $variable = $field['variable'];
            $key = 'extra_'.$variable;
            $rows = $this->rows((int) $field['id'], $courseId);
            if (self::isFile($field['valueType'])) {
                $previousFiles[$variable] = $rows;
                if (\in_array($variable, $removeFiles, true)) {
                    continue;
                }
            }
            if (!isset($params[$key]) && \in_array($field['valueType'], [ExtraField::FIELD_TYPE_DATE, ExtraField::FIELD_TYPE_DATETIME], true)) {
                // The legacy writer ignores empty dates. An explicit clear must remove only this field's rows.
                foreach ($rows as $row) {
                    $this->em->remove($row);
                }

                continue;
            }
            if ([] !== $rows && null !== $rows[0]->getComment()) {
                $params[$key.'_comment'] = $rows[0]->getComment();
            }
            $saveFields[] = $variable;
        }
        if ([] !== $saveFields) {
            // Without the fourth argument the old writer clears unrelated fields.
            (new ExtraFieldValue('course'))->saveFieldValues($params, false, false, $saveFields);
        }

        foreach ($previousFiles as $variable => $rows) {
            if (!\in_array($variable, $removeFiles, true)) {
                // The legacy file writer appends a row. Confirm the new asset exists before replacing the old reference.
                $oldIds = array_map(static fn (ExtraFieldValues $row): int => (int) $row->getId(), $rows);
                $created = array_values(array_filter(
                    $this->rows((int) $definitions[$variable]['id'], $courseId),
                    static fn (ExtraFieldValues $row): bool => !\in_array((int) $row->getId(), $oldIds, true)
                ));
                if (1 !== \count($created) || null === $created[0]->getAsset()) {
                    throw new InvalidArgumentException('Invalid format');
                }
            }
            // Match the user editor's retention policy: unlink the value, not the underlying stored asset.
            foreach ($rows as $row) {
                $this->em->remove($row);
            }
        }

        return [];
    }

    private static function isFile(int $type): bool
    {
        return \in_array($type, [ExtraField::FIELD_TYPE_FILE, ExtraField::FIELD_TYPE_FILE_IMAGE], true);
    }

    /**
     * @param list<ExtraFieldValues> $rows
     *
     * @return list<array{int, string|null}>
     */
    private function fileRevision(array $rows): array
    {
        return array_map(static fn (ExtraFieldValues $row): array => [
            (int) $row->getId(),
            null !== $row->getAsset() ? (string) $row->getAsset()->getId() : null,
        ], $rows);
    }

    private function safeFileContent(UploadedFile $file): bool
    {
        // An allowed filename must not disguise executable web content. Office packages can be detected as ZIP/OLE.
        $types = match (strtolower($file->getClientOriginalExtension())) {
            'jpg', 'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'pdf' => ['application/pdf'],
            'txt' => ['text/plain'],
            'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2'],
            'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2'],
            'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/CDFV2'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
            'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
            'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
            'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
            default => [],
        };

        return \in_array($file->getMimeType(), $types, true);
    }

    /**
     * @return list<ExtraFieldValues>
     */
    private function rows(int $fieldId, int $courseId): array
    {
        return array_values($this->em->getRepository(ExtraFieldValues::class)->findBy(['field' => $fieldId, 'itemId' => $courseId], ['id' => 'ASC']));
    }
}
