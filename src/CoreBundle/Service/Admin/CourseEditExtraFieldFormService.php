<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\ExtraField as CourseField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

use const PATHINFO_FILENAME;

/** Edit snapshots and shared persistence for validated administrative course fields. */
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
        return $this->load($courseId)[0];
    }

    /**
     * @return array{list<array<string, mixed>>, array<int, CourseField>, array<int, list<ExtraFieldValues>>, array<int, list<ExtraFieldRelTag>>}
     */
    private function load(int $courseId): array
    {
        // Administrative editing also includes fields hidden from self-service forms.
        [$entities, $metadata] = $this->validation->courseMetadata();
        if ([] === $entities) {
            return [[], [], [], []];
        }
        [$values, $relations] = $this->stored($courseId, array_keys($entities));
        $definitions = [];
        foreach ($this->form->buildDefinitionsFromRows($metadata) as $field) {
            $variable = $field['variable'];
            $id = (int) $metadata[$variable]['id'];
            $type = $field['valueType'];
            $stored = '';
            $fileExists = false;
            $multipleRows = false;
            $rows = [];
            $isFile = self::isFile($type);
            if (CourseField::FIELD_TYPE_TAG === $type) {
                $stored = [];
                foreach ($relations[$id] ?? [] as $relation) {
                    $tag = $relation->getTag();
                    if (null !== $tag) {
                        $stored[] = $tag->getTag();
                    }
                }
                sort($stored);
            } else {
                $rows = $values[$id] ?? [];
                $multipleRows = \count($rows) > 1;
                if ([] !== $rows) {
                    $stored = $rows[0]->getFieldValue() ?? '';
                    $fileExists = null !== $rows[0]->getAsset();
                }
            }
            $field = $this->validation->normalizeForEdit($field, $stored);
            $field['id'] = $id;
            $field['fileExists'] = $fileExists;
            // Never guess which historical row or checkbox representation to overwrite.
            $reason = null;
            if ($multipleRows) {
                $reason = 'duplicate_rows';
            } elseif (CourseField::FIELD_TYPE_CHECKBOX === $type && [] !== $field['options']) {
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
            if (CourseField::FIELD_TYPE_SELECT_MULTIPLE === $type && [] === $field['options']) {
                $reason ??= 'missing_options';
            }
            if (\in_array($type, [CourseField::FIELD_TYPE_RADIO, CourseField::FIELD_TYPE_SELECT, CourseField::FIELD_TYPE_TIMEZONE], true)
                && '' !== $field['initialValue'] && !\in_array($field['initialValue'], array_map('strval', array_column($field['options'], 'value')), true)
            ) {
                $reason ??= 'unknown_option';
            }
            if (CourseField::FIELD_TYPE_SELECT_MULTIPLE === $type && [] !== array_diff($field['initialValue'], array_column($field['options'], 'value'))) {
                $reason ??= 'unknown_option';
            }
            $field['readOnly'] = null !== $reason;
            $field['readOnlyReason'] = $reason;
            $definitions[] = $field;
        }

        return [$definitions, $entities, $values, $relations];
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
        $this->lockTagFields($variables);
        [$fields, $entities, $values, $relations] = $this->load($courseId);
        $definitions = array_column($fields, null, 'variable');
        $selected = [];
        $keys = ['changed_fields', 'original'];
        $fileKeys = [];
        $fileDefinitions = [];
        $removeFiles = [];
        $submitted = $request->request->all();
        $uploads = $request->files->all();
        foreach ($variables as $variable) {
            $field = $definitions[$variable] ?? null;
            if (!\is_array($field) || $field['readOnly'] || CourseField::FIELD_TYPE_DIVIDER === $field['valueType']) {
                throw new InvalidArgumentException('Invalid format');
            }
            if ($field['valueType'] < CourseField::FIELD_TYPE_TEXT || $field['valueType'] > CourseField::FIELD_TYPE_DURATION) {
                throw new InvalidArgumentException('Invalid format');
            }
            $revision = $field['fileRevision'] ?? $field['initialValue'];
            if (!\array_key_exists($variable, $original) || $revision !== $original[$variable]) {
                throw new ConflictHttpException('The course was modified. Reload the page before saving.');
            }
            $submittedValue = $submitted['extra_'.$variable] ?? null;
            if (\is_array($submittedValue)) {
                foreach ($submittedValue as $part) {
                    if (!\is_string($part)) {
                        throw new InvalidArgumentException('Invalid format');
                    }
                }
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
            if (\in_array($field['valueType'], [CourseField::FIELD_TYPE_GEOLOCALIZATION, CourseField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
                $keys[] = 'extra_'.$variable.'_coordinates';
            }
        }
        if (\count($keys) !== \count(array_unique($keys)) || [] !== array_diff(array_keys($submitted), $keys) || [] !== array_diff(array_keys($uploads), $fileKeys)) {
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
        $this->write($courseId, $selected, $params, $uploads, $entities, $values, $relations, $removeFiles);

        return [];
    }

    /**
     * Check storage constraints before the creation lifecycle can flush a course.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $params
     */
    public function validateCreation(array $fields, array $params, Request $request): void
    {
        foreach ($fields as $field) {
            $key = 'extra_'.$field['variable'];
            if (!isset($params[$key])) {
                continue;
            }
            $type = $field['valueType'];
            if (self::isFile($type)) {
                $file = $request->files->get($key);
                if (!$file instanceof UploadedFile || !$this->safeFileContent($file)) {
                    throw new InvalidArgumentException('Invalid format');
                }
            } elseif (CourseField::FIELD_TYPE_TAG === $type) {
                self::validateTags($params[$key]);
            } else {
                self::storageValue($type, $key, $params);
            }
        }
    }

    /**
     * Apply only collected values, preserving unrelated rows initialized by plugins or templates.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $params
     */
    public function saveCreation(int $courseId, array $fields, array $params, Request $request): void
    {
        $selected = array_filter($fields, static fn (array $field): bool => isset($params['extra_'.$field['variable']]));
        if ([] === $selected) {
            return;
        }
        $this->lockTagFields(array_column($selected, 'variable'));
        $ids = array_column($selected, 'id');
        $entities = [];
        foreach ($this->em->getRepository(CourseField::class)->findBy(['id' => $ids, 'itemType' => CourseField::COURSE_FIELD_TYPE]) as $entity) {
            $entities[$entity->getId()] = $entity;
        }
        [$values, $relations] = $this->stored($courseId, $ids);
        foreach ($selected as $field) {
            $id = $field['id'];
            $entity = $entities[$id] ?? null;
            if (null === $entity || !$entity->isVisibleToSelf() || $entity->getVariable() !== $field['variable']
                || $entity->getValueType() !== $field['valueType'] || \count($values[$id] ?? []) > 1
            ) {
                throw new InvalidArgumentException('Invalid format');
            }
        }
        $this->write($courseId, $selected, $params, $request->files->all(), $entities, $values, $relations, []);
    }

    /**
     * @param list<string> $variables
     */
    private function lockTagFields(array $variables): void
    {
        // Tag names and counters are shared across courses. Lock their fields before reading the snapshot.
        $this->em->createQueryBuilder()
            ->select('f.id')
            ->from(CourseField::class, 'f')
            ->where('f.itemType = :course AND f.valueType = :tag AND f.variable IN (:variables)')
            ->setParameter('course', CourseField::COURSE_FIELD_TYPE)
            ->setParameter('tag', CourseField::FIELD_TYPE_TAG)
            ->setParameter('variables', $variables)
            ->orderBy('f.id', 'ASC')
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getScalarResult()
        ;
    }

    /**
     * @param list<int> $ids
     *
     * @return array{array<int, list<ExtraFieldValues>>, array<int, list<ExtraFieldRelTag>>}
     */
    private function stored(int $courseId, array $ids): array
    {
        $values = $relations = [];
        $storedRows = $this->em->getRepository(ExtraFieldValues::class)
            ->getByItemIdsAndFieldIds([$courseId], $ids, CourseField::COURSE_FIELD_TYPE)
        ;
        usort($storedRows, static fn (ExtraFieldValues $a, ExtraFieldValues $b): int => $a->getId() <=> $b->getId());
        foreach ($storedRows as $row) {
            $values[(int) $row->getField()->getId()][] = $row;
        }

        /** @var list<ExtraFieldRelTag> $links */
        $links = $this->em->createQueryBuilder()
            ->select('r', 't')
            ->from(ExtraFieldRelTag::class, 'r')
            ->leftJoin('r.tag', 't')
            ->where('r.itemId = :course AND r.field IN (:fields)')
            ->setParameter('course', $courseId)
            ->setParameter('fields', $ids)
            ->getQuery()->getResult()
        ;
        foreach ($links as $link) {
            $relations[(int) $link->getField()->getId()][] = $link;
        }

        return [$values, $relations];
    }

    private function write(int $courseId, array $selected, array $params, array $uploads, array $entities, array $values, array $relations, array $removeFiles): void
    {
        foreach ($selected as $field) {
            $id = $field['id'];
            $variable = $field['variable'];
            $key = 'extra_'.$variable;
            $type = $field['valueType'];
            $entity = $entities[$id];
            if (CourseField::FIELD_TYPE_TAG === $type) {
                $this->syncTags($entity, $courseId, $relations[$id] ?? [], $params[$key] ?? []);

                continue;
            }

            $row = $values[$id][0] ?? null;
            if (\in_array($variable, $removeFiles, true)
                || (!isset($params[$key]) && \in_array($type, [CourseField::FIELD_TYPE_DATE, CourseField::FIELD_TYPE_DATETIME], true))
            ) {
                if (null !== $row) {
                    $this->em->remove($row);
                }

                continue;
            }

            if (null === $row) {
                $row = (new ExtraFieldValues())->setItemId($courseId)->setField($entity);
                $this->em->persist($row);
            }
            if (self::isFile($type)) {
                // Replace only this reference. An existing asset may be shared.
                $file = $uploads[$key];
                $name = preg_replace('/[^a-zA-Z0-9_-]+/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                $title = $type.'_'.$courseId.'_'.substr((string) $name, 0, 160).'.'.strtolower($file->getClientOriginalExtension());
                $asset = (new Asset())
                    ->setCategory(Asset::EXTRA_FIELD)
                    ->setTitle($title)
                    ->setFile(new UploadedFile($file->getPathname(), $title, $file->getMimeType(), null, true))
                ;
                $this->em->persist($asset);
                $row->setAsset($asset)->setFieldValue('1');
            } else {
                $row->setFieldValue(self::storageValue($type, $key, $params));
            }
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function storageValue(int $type, string $key, array $params): string
    {
        $value = $params[$key] ?? '';
        if (CourseField::FIELD_TYPE_CHECKBOX === $type) {
            return isset($value[$key]) ? '1' : '0';
        }
        if (\in_array($type, [CourseField::FIELD_TYPE_GEOLOCALIZATION, CourseField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
            if (str_contains($value, '::') || \strlen($params[$key.'_coordinates'] ?? '') > 255) {
                throw new InvalidArgumentException('Invalid format');
            }

            return isset($params[$key.'_coordinates']) ? $value.'::'.$params[$key.'_coordinates'] : $value;
        }
        if (!\is_array($value)) {
            return (string) $value;
        }
        if (CourseField::FIELD_TYPE_SELECT_MULTIPLE === $type) {
            foreach ($value as $entry) {
                if (str_contains($entry, ';')) {
                    throw new InvalidArgumentException('Invalid format');
                }
            }
            $result = implode(';', $value);
            if (\strlen($result) > 65535) {
                throw new InvalidArgumentException('Invalid format');
            }

            return $result;
        }
        $parts = [$value[$key] ?? '', $value[$key.'_second'] ?? ''];
        if (CourseField::FIELD_TYPE_TRIPLE_SELECT === $type) {
            $parts[] = $value[$key.'_third'] ?? '';

            return implode(';', $parts);
        }

        return implode('::', $parts);
    }

    /**
     * @param list<string> $names
     */
    private static function validateTags(array $names): void
    {
        $seen = [];
        foreach ($names as $name) {
            $normalized = mb_strtolower($name);
            if (mb_strlen($name) > 255 || isset($seen[$normalized])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $seen[$normalized] = true;
        }
    }

    /**
     * @param list<ExtraFieldRelTag> $links
     * @param list<string>           $names
     */
    private function syncTags(CourseField $field, int $courseId, array $links, array $names): void
    {
        $wanted = [];
        self::validateTags($names);
        foreach ($names as $name) {
            $tag = $this->em->getRepository(Tag::class)->findOneBy(['field' => $field, 'tag' => $name]);
            if (null === $tag) {
                $tag = (new Tag())->setField($field)->setTag($name);
                $this->em->persist($tag);
            }
            $wanted[spl_object_id($tag)] = $tag;
        }

        $repository = $this->em->getRepository(ExtraFieldRelTag::class);
        $removed = [];
        foreach ($links as $link) {
            $tag = $link->getTag();
            if (null === $tag || $tag->getField() !== $field) {
                throw new InvalidArgumentException('Invalid format');
            }
            $id = spl_object_id($tag);
            if (isset($wanted[$id])) {
                unset($wanted[$id]);

                continue;
            }
            $this->em->remove($link);
            $removed[$id] = ($removed[$id] ?? $repository->count(['tag' => $tag])) - 1;
            $tag->setCount($removed[$id]);
        }
        foreach ($wanted as $tag) {
            $count = null === $tag->getId() ? 0 : $repository->count(['tag' => $tag]);
            $tag->setCount($count + 1);
            $this->em->persist((new ExtraFieldRelTag())->setField($field)->setItemId($courseId)->setTag($tag));
        }
    }

    private static function isFile(int $type): bool
    {
        return \in_array($type, [CourseField::FIELD_TYPE_FILE, CourseField::FIELD_TYPE_FILE_IMAGE], true);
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
}
