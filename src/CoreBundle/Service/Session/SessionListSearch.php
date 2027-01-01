<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\GridFilterApplier;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use JsonException;

use const JSON_THROW_ON_ERROR;

/**
 * The advanced search of the session list: conditions on its columns and on the extra fields of the sessions, joined
 * by AND or OR.
 */
class SessionListSearch
{
    private const array COLUMNS = [
        'title' => 's.title',
        'category_name' => 'sc.title',
        'display_start_date' => 's.display_start_date',
        'display_end_date' => 's.display_end_date',
        'status' => 's.status',
    ];
    private const array DATE_COLUMNS = ['display_start_date', 'display_end_date'];
    private const string EXTRA_PREFIX = 'extra_';
    private const array TEXT_OPERATORS = ['cn', 'nc'];
    private const array DATE_OPERATORS = ['gt', 'ge', 'lt', 'le'];
    private const array CHOICE_OPERATORS = ['eq', 'ne'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * The extra fields that can be searched: the ones with a filter that the learner may see.
     *
     * @return list<array{field: string, label: string, choices: list<array{value: string, label: string}>|null}>
     */
    public function getFields(): array
    {
        $fields = [];
        foreach ($this->findExtraFields() as $field) {
            $choices = null;
            if (ExtraField::FIELD_TYPE_SELECT === $field->getValueType()) {
                $choices = array_map(
                    static fn (ExtraFieldOptions $option): array => [
                        'value' => (string) $option->getValue(),
                        'label' => (string) $option->getDisplayText(),
                    ],
                    array_values($field->getOptions()->toArray()),
                );
            }
            $fields[] = [
                'field' => self::EXTRA_PREFIX.$field->getVariable(),
                'label' => (string) ($field->getDisplayText() ?: $field->getVariable()),
                'choices' => $choices,
            ];
        }

        return $fields;
    }

    /**
     * @param string $json {"groupOp": "AND"|"OR", "rules": [{"field": string, "op": string, "data": string}]}
     *
     * @return array{groupOp: string, rules: list<array{field: string, op: string, data: string}>}
     *
     * @throws InvalidArgumentException when a rule is not one of the search form
     */
    public function parse(string $json): array
    {
        if ('' === trim($json)) {
            return ['groupOp' => 'AND', 'rules' => []];
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The conditions are not valid.');
        }

        $rules = [];
        foreach (\is_array($data['rules'] ?? null) ? $data['rules'] : [] as $rule) {
            if (!\is_array($rule) || !\is_string($rule['field'] ?? null) || !\is_string($rule['op'] ?? null)) {
                throw new InvalidArgumentException('The conditions are not valid.');
            }
            $value = \is_scalar($rule['data'] ?? null) ? trim((string) $rule['data']) : '';
            if ('' !== $value) {
                $rules[] = ['field' => $rule['field'], 'op' => $rule['op'], 'data' => $value];
            }
        }

        return ['groupOp' => 'OR' === ($data['groupOp'] ?? 'AND') ? 'OR' : 'AND', 'rules' => $rules];
    }

    /**
     * @param array{groupOp: string, rules: list<array{field: string, op: string, data: string}>} $search
     *
     * @return list<int> the sessions that meet the conditions, whoever may see them
     *
     * @throws InvalidArgumentException
     */
    public function findSessionIds(array $search, DateTimeZone $timezone): array
    {
        $qb = $this->entityManager->getConnection()->createQueryBuilder()
            ->select('s.id')
            ->from('session', 's')
            ->leftJoin('s', 'session_category', 'sc', 's.session_category_id = sc.id')
        ;
        $extraFields = $this->findExtraFields();

        $predicates = [];
        foreach ($search['rules'] as $index => $rule) {
            $parameter = 'rule_'.$index;
            if (isset(self::COLUMNS[$rule['field']])) {
                $isDate = \in_array($rule['field'], self::DATE_COLUMNS, true);
                $this->assertOperator($rule['op'], match (true) {
                    $isDate => self::DATE_OPERATORS,
                    'status' === $rule['field'] => self::CHOICE_OPERATORS,
                    default => self::TEXT_OPERATORS,
                });
                $value = $isDate ? $this->toUtc($rule['data'], $timezone) : $rule['data'];
                $predicates[] = GridFilterApplier::predicate(
                    $qb,
                    new GridFilter($rule['field'], $rule['op'], $value),
                    self::COLUMNS,
                    $parameter,
                );

                continue;
            }

            $field = $extraFields[$rule['field']] ?? null;
            if (!$field instanceof ExtraField) {
                throw new InvalidArgumentException('The sessions cannot be searched by this field.');
            }
            [$kind, $operators] = match ($field->getValueType()) {
                ExtraField::FIELD_TYPE_SELECT => [ExtraFieldFilter::OPTION, self::CHOICE_OPERATORS],
                ExtraField::FIELD_TYPE_TAG => [ExtraFieldFilter::TAG, self::TEXT_OPERATORS],
                default => [ExtraFieldFilter::VALUE, self::TEXT_OPERATORS],
            };
            $this->assertOperator($rule['op'], $operators);
            $predicates[] = ExtraFieldFilterApplier::predicate(
                $qb,
                new ExtraFieldFilter((int) $field->getId(), $kind, $rule['op'], [$rule['data']]),
                's.id',
                $parameter,
            );
        }
        if ([] !== $predicates) {
            $qb->where('('.implode(' '.$search['groupOp'].' ', $predicates).')');
        }

        return array_map('intval', $qb->executeQuery()->fetchFirstColumn());
    }

    /**
     * The extra fields used by the conditions, which the list shows as columns.
     *
     * @param array{groupOp: string, rules: list<array{field: string, op: string, data: string}>} $search
     * @param list<int>                                                                           $sessionIds
     *
     * @return array{columns: list<array{field: string, label: string}>, values: array<int, array<string, string>>}
     */
    public function getSearchedColumns(array $search, array $sessionIds): array
    {
        $extraFields = array_intersect_key($this->findExtraFields(), array_flip(array_column($search['rules'], 'field')));
        $columns = [];
        $labels = [];
        foreach ($extraFields as $name => $field) {
            $columns[] = ['field' => $name, 'label' => (string) ($field->getDisplayText() ?: $field->getVariable())];
            foreach ($field->getOptions() as $option) {
                $labels[$name][(string) $option->getValue()] = (string) $option->getDisplayText();
            }
        }
        if ([] === $columns || [] === $sessionIds) {
            return ['columns' => $columns, 'values' => []];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('value.itemId AS sessionId', 'field.variable AS variable', 'value.fieldValue AS content')
            ->from(ExtraFieldValues::class, 'value')
            ->innerJoin('value.field', 'field')
            ->where('field.id IN (:fields)')
            ->andWhere('value.itemId IN (:sessions)')
            ->setParameter('fields', array_map(static fn (ExtraField $field): int => (int) $field->getId(), array_values($extraFields)), ArrayParameterType::INTEGER)
            ->setParameter('sessions', $sessionIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getArrayResult()
        ;

        $values = [];
        foreach ($rows as $row) {
            $name = self::EXTRA_PREFIX.$row['variable'];
            $content = (string) $row['content'];
            $values[(int) $row['sessionId']][$name] = $labels[$name][$content] ?? $content;
        }

        return ['columns' => $columns, 'values' => $values];
    }

    /**
     * @return array<string, ExtraField> by the name of the field in the conditions
     */
    private function findExtraFields(): array
    {
        $fields = [];
        foreach ($this->entityManager->getRepository(ExtraField::class)->findBy(
            ['itemType' => ExtraField::SESSION_FIELD_TYPE, 'visibleToSelf' => true, 'filter' => true],
            ['displayText' => 'ASC'],
        ) as $field) {
            // The old list offered the double selects, but their condition was never applied.
            if (ExtraField::FIELD_TYPE_DOUBLE_SELECT !== $field->getValueType()) {
                $fields[self::EXTRA_PREFIX.$field->getVariable()] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param list<string> $allowed
     */
    private function assertOperator(string $operator, array $allowed): void
    {
        if (!\in_array($operator, $allowed, true)) {
            throw new InvalidArgumentException('The operator is not valid for this field.');
        }
    }

    private function toUtc(string $value, DateTimeZone $timezone): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $timezone);
        if (false === $date) {
            throw new InvalidArgumentException('The date is not valid.');
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
