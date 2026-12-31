<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\ExtraField as Field;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Security\Upload\AntivirusGuard;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField;
use finfo;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const FILEINFO_MIME_TYPE;
use const PATHINFO_EXTENSION;

/** Session-specific visibility rules; reuse the existing administrative field validator. */
final readonly class SessionCreationExtraFields
{
    private const int MAX_FILE_SIZE = 5 * 1024 * 1024;

    public function __construct(
        private UserExtraFieldFormService $form,
        private CourseCreationExtraFieldFormService $validator,
        private EntityManagerInterface $em,
        private AssetRepository $assets,
        private AntivirusGuard $antivirus,
        private TranslatorInterface $translator,
    ) {}

    public function configuration(bool $admin, ?int $templateId = null): array
    {
        $legacy = new ExtraField('session');
        $metadata = [];
        $unsupported = false;
        foreach ($legacy->get_all([], 'option_order') as $field) {
            if (!$admin && empty($field['visible_to_self'])) {
                continue;
            }
            $type = (int) $field['value_type'];
            // Historical duplicates and unsupported definitions are not silently rewritten.
            if ($type < 1 || $type > 28 || isset($metadata[$field['variable']])
                || 'multiple_language' === $field['variable']) {
                $unsupported = true;
            }
            $metadata[$field['variable']] = $field;
        }
        if ($unsupported) {
            return ['legacyRequired' => true, 'fields' => []];
        }
        $stored = [];
        $fileRows = [];
        if (null !== $templateId && [] !== $metadata) {
            // Scope values to the session field definitions, even when another item type uses the same ID.
            $fieldIds = array_map('intval', array_column($metadata, 'id'));
            foreach ($this->em->getRepository(ExtraFieldValues::class)->findBy(['field' => $fieldIds, 'itemId' => $templateId], ['id' => 'ASC']) as $record) {
                $fieldId = (int) $record->getField()->getId();
                if (self::isFile($record->getField()->getValueType())) {
                    $fileRows[$fieldId][] = $record;
                    if (\count($fileRows[$fieldId]) > 1 || (null !== $record->getAsset() && Asset::EXTRA_FIELD !== $record->getAsset()->getCategory())) {
                        return ['legacyRequired' => true, 'fields' => []];
                    }
                }
                $stored[$fieldId] ??= $record->getFieldValue();
            }
        }
        $fields = [];
        foreach ($this->form->buildDefinitions(array_keys($metadata), 'session') as $field) {
            $variable = $field['variable'];
            $value = $stored[(int) $metadata[$variable]['id']] ?? $field['defaultValue'];
            if (null !== $templateId && Field::FIELD_TYPE_TAG === $field['valueType']) {
                // Session tags use extra_field_rel_tag, not the user tag relation.
                $value = [];
                foreach ($this->em->getRepository(ExtraFieldRelTag::class)->findBy(['field' => (int) $metadata[$variable]['id'], 'itemId' => $templateId], ['id' => 'ASC']) as $relation) {
                    if (null !== $relation->getTag()) {
                        $value[] = $relation->getTag()->getTag();
                    }
                }
            }
            // This method normalizes the shared field format; the course-specific language
            // exception above is deliberately excluded from the session form.
            $field = $this->validator->normalizeForEdit($field, $value);
            $field['readOnly'] = !$admin && empty($metadata[$variable]['changeable']);
            $field['id'] = (int) $metadata[$variable]['id'];
            if ('' !== $field['helperText']) {
                $field['helperText'] = $this->translator->trans($field['helperText']);
            }
            if (self::isFile($field['valueType'])) {
                $row = $fileRows[$field['id']][0] ?? null;
                $asset = $row?->getAsset();
                $field['initialValue'] = null === $asset ? '' : '/admin/session-extra-file-data/'.$templateId.'/'.$field['id'];
                $field['fileName'] = null === $asset ? '' : $this->fileName($asset->getOriginalName() ?: ($asset->getTitle() ?? ''));
                $field['fileRevision'] = null === $row ? null : [(int) $row->getId(), $asset?->getId()->toRfc4122()];
            }
            $fields[] = $field;
        }

        return ['legacyRequired' => false, 'fields' => $fields];
    }

    /**
     * Validate uploads and template copies before the session is written.
     */
    public function collect(Request $request, array $definitions, ?int $templateId = null, bool $editing = false): array
    {
        $fileDefinitions = array_values(array_filter($definitions, static fn (array $field): bool => !$field['readOnly'] && self::isFile($field['valueType'])));
        $errors = $this->form->validate($request, $fileDefinitions, true);
        $files = [];
        $total = 0;
        $params = $request->request->all();
        foreach ($fileDefinitions as $field) {
            $variable = $field['variable'];
            if (isset($errors[$variable])) {
                continue;
            }
            $key = 'extra_'.$variable;
            $upload = $request->files->get($key);
            $remove = $params[$key.'_remove'] ?? null;
            if ('1' === $remove && null === $upload) {
                if ($editing) {
                    $files[$field['id']] = null;
                }

                continue;
            }
            if (null !== $remove || (null !== $upload && !$upload instanceof UploadedFile)) {
                $errors[$variable] = 'Invalid format';

                continue;
            }

            try {
                if ($upload instanceof UploadedFile) {
                    $name = $this->fileName($upload->getClientOriginalName());
                    $extension = strtolower($upload->getClientOriginalExtension());
                    $mime = (string) $upload->getMimeType();
                    if (!$this->validMime($field['valueType'], $extension, $mime)) {
                        throw new InvalidArgumentException('This file type is not allowed.');
                    }
                    if (str_starts_with($mime, 'image/') && !$this->validImage(@getimagesize($upload->getPathname()), $mime)) {
                        throw new InvalidArgumentException('Only PNG, JPG or GIF images allowed');
                    }
                    $this->antivirus->assertPath($upload->getPathname(), $name, 'session_extra_field');
                    $files[$field['id']] = ['upload' => $upload, 'name' => $name, 'extension' => $extension, 'mime' => $mime, 'crop' => ''];
                    $total += (int) $upload->getSize();
                } elseif (null !== $templateId && '' !== $field['initialValue']) {
                    $file = $this->readFile($templateId, $field['id'], $field['valueType']);
                    $files[$field['id']] = $file;
                    $total += \strlen($file['content']);
                } elseif ($editing) {
                    throw new InvalidArgumentException('Invalid format');
                }
                if ($total > 25 * 1024 * 1024) {
                    throw new InvalidArgumentException('The file is too large.');
                }
            } catch (InvalidArgumentException $exception) {
                $errors[$variable] = $exception->getMessage();
            }
        }
        if ([] !== $errors) {
            return ['values' => [], 'files' => [], 'errors' => $errors];
        }
        // Never pass files to the legacy writer: it uses non-unique names and appends duplicate rows.
        $ordinary = array_values(array_filter($definitions, static fn (array $field): bool => !self::isFile($field['valueType'])));

        return $this->validator->collect($request, $ordinary) + ['files' => $files];
    }

    /**
     * Caller owns authorization and the transaction. Keep old assets for existing references.
     */
    public function persistFiles(int $itemId, array $files, int $itemType = Field::SESSION_FIELD_TYPE): void
    {
        foreach ($files as $fieldId => $file) {
            $field = $this->em->find(Field::class, $fieldId);
            if (!$field instanceof Field || $itemType !== $field->getItemType() || !self::isFile($field->getValueType())) {
                throw new InvalidArgumentException('Invalid format');
            }
            $rows = $this->rows($itemId, $fieldId);
            if (\count($rows) > 1) {
                throw new InvalidArgumentException('Invalid format');
            }
            if (null !== $file) {
                $asset = (new Asset())
                    ->setCategory(Asset::EXTRA_FIELD)
                    ->setTitle((Field::SESSION_FIELD_TYPE === $itemType ? 'session' : 'item').'-extra-'.bin2hex(random_bytes(16)).'.'.$file['extension'])
                    ->setCrop($file['crop'])
                ;
                // Vich records the upload's original name separately from the unique physical title.
                $asset->setFile($file['upload'] ?? CreateUploadedFileHelper::fromString($file['name'], $file['mime'], $file['content']));
                $this->em->persist($asset);
                $row = $rows[0] ?? (new ExtraFieldValues())->setItemId($itemId)->setField($field);
                $row->setFieldValue('1')->setAsset($asset);
                $this->em->persist($row);
            } else {
                foreach ($rows as $row) {
                    $this->em->remove($row);
                }
            }
        }
        $this->em->flush();
    }

    /**
     * Read only the asset belonging to a server-resolved field and session.
     */
    public function readFile(int $sessionId, int $fieldId, int $type): array
    {
        $rows = $this->rows($sessionId, $fieldId);
        $asset = 1 === \count($rows) ? $rows[0]->getAsset() : null;
        if (null === $asset || Asset::EXTRA_FIELD !== $asset->getCategory()) {
            throw new InvalidArgumentException('Invalid format');
        }
        $extension = strtolower(pathinfo($asset->getTitle() ?? '', PATHINFO_EXTENSION));

        try {
            $path = $this->assets->getStorage()->resolveUri($asset);
            if (null === $path || '' === $path) {
                throw new RuntimeException('Missing session extra field file.');
            }
            $stream = $this->assets->getFileSystem()->readStream($path);

            try {
                $content = stream_get_contents($stream, self::MAX_FILE_SIZE + 1);
            } finally {
                fclose($stream);
            }
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Invalid format', 0, $exception);
        }
        if (false === $content || '' === $content || \strlen($content) > self::MAX_FILE_SIZE) {
            throw new InvalidArgumentException('The file is too large.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (!\is_string($mime) || !$this->validMime($type, $extension, $mime)) {
            throw new InvalidArgumentException('This file type is not allowed.');
        }

        if (str_starts_with($mime, 'image/') && !$this->validImage(@getimagesizefromstring($content), $mime)) {
            throw new InvalidArgumentException('Only PNG, JPG or GIF images allowed');
        }

        return ['content' => $content, 'mime' => $mime, 'extension' => $extension, 'name' => $this->fileName($asset->getOriginalName() ?: ($asset->getTitle() ?? '')), 'crop' => $asset->getCrop() ?? ''];
    }

    private function rows(int $sessionId, int $fieldId): array
    {
        return $this->em->getRepository(ExtraFieldValues::class)->findBy(['field' => $fieldId, 'itemId' => $sessionId], ['id' => 'ASC']);
    }

    private static function isFile(int $type): bool
    {
        return \in_array($type, [Field::FIELD_TYPE_FILE, Field::FIELD_TYPE_FILE_IMAGE], true);
    }

    private function fileName(string $name): string
    {
        $name = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename(str_replace('\\', '/', $name)));

        return substr($name ?: 'attachment', -180);
    }

    private function validImage(array|false $image, string $mime): bool
    {
        return false !== $image && $mime === $image['mime'] && $image[0] > 0 && $image[1] > 0 && $image[0] * $image[1] <= 40000000;
    }

    private function validMime(int $type, string $extension, string $mime): bool
    {
        if (Field::FIELD_TYPE_FILE_IMAGE === $type && !\in_array($extension, ['png', 'jpg', 'jpeg', 'gif'], true)) {
            return false;
        }
        $types = match ($extension) {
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

        return \in_array($mime, $types, true);
    }
}
