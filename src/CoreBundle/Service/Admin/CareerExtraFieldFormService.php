<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\ExtraField as Field;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField;
use ExtraFieldValue;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/** Reuse the existing field metadata, validation and scoped legacy persistence. */
final readonly class CareerExtraFieldFormService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserExtraFieldFormService $form,
        private CourseCreationExtraFieldFormService $validation,
    ) {}

    public function configuration(int $careerId): array
    {
        $metadata = [];
        foreach ((new ExtraField('career'))->get_all([], 'option_order') as $field) {
            $metadata[$field['variable']][] = $field;
        }
        $stored = [];
        if ($careerId > 0) {
            $rows = $this->em->createQueryBuilder()->select('v, f')->from(ExtraFieldValues::class, 'v')
                ->join('v.field', 'f')->where('f.itemType = :type')->andWhere('v.itemId = :id')
                ->setParameter('type', Field::CAREER_FIELD_TYPE)->setParameter('id', $careerId)
                ->orderBy('v.id', 'ASC')->getQuery()->getResult()
            ;
            foreach ($rows as $row) {
                $stored[(int) $row->getField()->getId()][] = $row;
            }
        }
        $fields = [];
        $unsupported = [];
        $revisionData = [];
        foreach ($this->form->buildDefinitions(array_keys($metadata), 'career') as $field) {
            $variable = $field['variable'];
            $definition = $metadata[$variable];
            $id = (int) $definition[0]['id'];
            $rows = $stored[$id] ?? [];
            $type = $field['valueType'];
            // Imported graphs, assets, tags and geolocation have separate storage conventions.
            // Never serialize or clear them as ordinary text fields.
            if ('career_diagram' === $variable || 'multiple_language' === $variable || 1 !== \count($definition)
                || \count($rows) > 1 || ([] !== $rows && null !== $rows[0]->getAsset())
                || $type < 1 || $type > 28 || \in_array($type, [10, 16, 18, 24, 25], true)
                || (13 === $type && [] !== $field['options'])
                || ('career_urls' === $variable && !\in_array($type, [1, 2], true))
            ) {
                $unsupported[] = ['variable' => $variable, 'label' => $field['displayText']];

                continue;
            }
            $raw = [] !== $rows ? ($rows[0]->getFieldValue() ?? '') : ($careerId ? '' : $field['defaultValue']);
            $field = $this->validation->normalizeForEdit($field, $raw);
            if (3 === $type && !$careerId && '' === $field['initialValue']) {
                $field['initialValue'] = $field['defaultValue'];
            }
            $field['id'] = $id;
            $field['readOnly'] = false;
            $fields[] = $field;
            $revisionData[] = [$field, [] !== $rows ? [$rows[0]->getId(), $rows[0]->getFieldValue(), $rows[0]->getComment()] : null];
        }

        return ['fields' => $fields, 'unsupported' => $unsupported, 'revision' => hash('sha256', serialize($revisionData))];
    }

    /**
     * Validate the complete patch before making any changes, including clearing optional dates.
     */
    public function prepare(array $configuration, mixed $patch): array
    {
        if (!\is_array($patch) || \count($patch) > 500) {
            return ['errors' => ['_' => 'Invalid format'], 'fields' => [], 'values' => []];
        }
        $definitions = array_column($configuration['fields'], null, 'variable');
        $selected = [];
        $params = [];
        foreach ($patch as $variable => $value) {
            $field = $definitions[$variable] ?? null;
            if (null === $field || 9 === $field['valueType']) {
                return ['errors' => ['_' => 'Invalid format'], 'fields' => [], 'values' => []];
            }
            if ('career_urls' === $variable && (!\is_string($value) || !CareerDiagramData::validLinkList($value))) {
                return ['errors' => [$variable => 'Invalid format'], 'fields' => [], 'values' => []];
            }
            $key = 'extra_'.$variable;
            if (\in_array($field['valueType'], [8, 26, 27], true)) {
                if (!\is_array($value) || !array_is_list($value) || \count($value) > 3) {
                    return ['errors' => [$variable => 'Invalid format'], 'fields' => [], 'values' => []];
                }
                $value = [$key => $value[0] ?? '', $key.'_second' => $value[1] ?? ''] + (27 === $field['valueType'] ? [$key.'_third' => $value[2] ?? ''] : []);
            }
            $params[$key] = $value;
            $selected[] = $field;
        }
        $result = $this->validation->collect(new Request([], $params), $selected);

        return ['errors' => $result['errors'], 'fields' => $selected, 'values' => $result['values']];
    }

    /**
     * The caller holds the career write lock and transaction. Only submitted fields are written.
     */
    public function persist(int $careerId, array $prepared): void
    {
        $params = $prepared['values'] + ['item_id' => $careerId];
        $saveFields = [];
        foreach ($prepared['fields'] as $field) {
            $variable = $field['variable'];
            $key = 'extra_'.$variable;
            $rows = $this->em->getRepository(ExtraFieldValues::class)->findBy(['field' => $field['id'], 'itemId' => $careerId]);
            if (\count($rows) > 1) {
                throw new RuntimeException('Ambiguous career extra field values.');
            }
            if (!isset($params[$key]) && \in_array($field['valueType'], [6, 7], true)) {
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
            if (false === (new ExtraFieldValue('career'))->saveFieldValues($params, false, false, $saveFields)) {
                throw new RuntimeException('Unable to save career extra fields.');
            }
        }
        $this->em->flush();
    }
}
