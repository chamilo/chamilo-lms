<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;

/**
 * Applies extra field conditions (ExtraFieldFilter) to a DBAL QueryBuilder over any item table (session, course,
 * user...: the item is identified by its alias in the query and its "id" column). Every value is bound.
 *
 * Two shapes, both with the semantics of ExtraField::parseConditions() / get_where_clause() for a single rule:
 * - predicate(): an EXISTS sub-query (no duplicated rows), used by the sessions admin list;
 * - join(): the shape of parseConditions(): extra_field_values (+ extra_field_options for a select field, or
 *   extra_field_rel_tag + tag for a tag field) INNER JOINed under the item. As in parseConditions(), the join on the
 *   values only matches the item, and the field is part of the condition: an item with no value row at all is dropped
 *   whatever the operator, and a value join duplicates the item once per value row, so callers select DISTINCT ids.
 *
 * The comparison of a value is the one of GridFilterApplier. Several values (cn, nc, in, ni): the operator on the
 * values joined with ";", then "OR LIKE" on each one (the later ones are always LIKE, even for nc/ni, as in
 * get_where_clause()). A multi-value rule keeps the substring matching of the LIKE ("1" matches "10").
 */
final class ExtraFieldFilterApplier
{
    private const VALUES = 'extra_field_values';

    private const OPTIONS = 'extra_field_options';

    private const REL_TAG = 'extra_field_rel_tag';

    private const TAG = 'tag';

    /**
     * EXISTS predicate of one filter for the item whose id column is $itemIdColumn (e.g. "s.id").
     */
    public static function predicate(QueryBuilder $qb, ExtraFieldFilter $filter, string $itemIdColumn, string $parameter): string
    {
        $fieldParameter = $parameter.'_field';
        $qb->setParameter($fieldParameter, $filter->fieldId);

        if (ExtraFieldFilter::ANY === $filter->kind) {
            return 'EXISTS (SELECT 1 FROM '.self::VALUES.' efv WHERE efv.item_id = '.$itemIdColumn.' AND efv.field_id = :'.$fieldParameter.')';
        }

        if (ExtraFieldFilter::TAG === $filter->kind) {
            return 'EXISTS (SELECT 1 FROM '.self::REL_TAG.' efrt INNER JOIN '.self::TAG.' t ON t.id = efrt.tag_id'
                .' WHERE efrt.item_id = '.$itemIdColumn.' AND efrt.field_id = :'.$fieldParameter
                .' AND '.self::tagCondition($qb, $filter, 't.tag', $parameter).')';
        }

        $from = self::VALUES.' efv';
        if (ExtraFieldFilter::OPTION === $filter->kind) {
            $from .= ' INNER JOIN '.self::OPTIONS.' efo ON (efv.field_id = efo.field_id AND efv.field_value = efo.option_value)';
        }

        return 'EXISTS (SELECT 1 FROM '.$from.' WHERE efv.item_id = '.$itemIdColumn.' AND efv.field_id = :'.$fieldParameter
            .' AND '.self::valueCondition($qb, $filter, self::column($filter), $parameter).')';
    }

    /**
     * Adds the INNER JOINs of one filter under $itemAlias and returns its condition (to put in the WHERE). The join
     * aliases and parameters start with $prefix, which must be unique per filter in the query.
     */
    public static function join(QueryBuilder $qb, string $itemAlias, ExtraFieldFilter $filter, string $prefix): string
    {
        $fieldParameter = $prefix.'_field';
        $qb->setParameter($fieldParameter, $filter->fieldId);

        if (ExtraFieldFilter::TAG === $filter->kind) {
            $qb->innerJoin(
                $itemAlias,
                self::REL_TAG,
                $prefix.'_rel',
                $prefix.'_rel.field_id = :'.$fieldParameter.' AND '.$prefix.'_rel.item_id = '.$itemAlias.'.id'
            );
            $qb->innerJoin($prefix.'_rel', self::TAG, $prefix.'_tag', $prefix.'_tag.id = '.$prefix.'_rel.tag_id');

            return self::tagCondition($qb, $filter, $prefix.'_tag.tag', $prefix);
        }

        $qb->innerJoin($itemAlias, self::VALUES, $prefix.'_fv', $prefix.'_fv.item_id = '.$itemAlias.'.id');
        $condition = $prefix.'_fv.field_id = :'.$fieldParameter;
        if (ExtraFieldFilter::OPTION === $filter->kind) {
            $qb->innerJoin(
                $prefix.'_fv',
                self::OPTIONS,
                $prefix.'_fvo',
                $prefix.'_fv.field_id = '.$prefix.'_fvo.field_id AND '.$prefix.'_fv.field_value = '.$prefix.'_fvo.option_value'
            );
        }
        if (ExtraFieldFilter::ANY === $filter->kind) {
            return $condition;
        }

        return $condition.' AND '.self::valueCondition(
            $qb,
            $filter,
            ExtraFieldFilter::OPTION === $filter->kind ? $prefix.'_fvo.option_value' : $prefix.'_fv.field_value',
            $prefix
        );
    }

    /**
     * Joins and conditions of several filters: each condition is wrapped in parentheses and they are joined by AND or
     * OR. Does nothing without filters.
     *
     * @param list<ExtraFieldFilter> $filters
     */
    public static function applyJoins(QueryBuilder $qb, string $itemAlias, array $filters, string $groupOperator = 'AND', string $prefix = 'efx'): void
    {
        if (!\in_array($groupOperator, ['AND', 'OR'], true)) {
            throw new InvalidArgumentException('The group operator must be AND or OR.');
        }
        $conditions = [];
        foreach (array_values($filters) as $index => $filter) {
            $conditions[] = '('.self::join($qb, $itemAlias, $filter, $prefix.$index).')';
        }
        if ([] !== $conditions) {
            $qb->andWhere('('.implode(' '.$groupOperator.' ', $conditions).')');
        }
    }

    private static function column(ExtraFieldFilter $filter): string
    {
        return ExtraFieldFilter::OPTION === $filter->kind ? 'efo.option_value' : 'efv.field_value';
    }

    /**
     * Any tag LIKE any of the values ("%value%", operator ignored, no trim: as parseConditions()).
     */
    private static function tagCondition(QueryBuilder $qb, ExtraFieldFilter $filter, string $column, string $parameter): string
    {
        $likes = [];
        foreach (array_values($filter->values) as $index => $value) {
            $qb->setParameter($parameter.'_'.$index, '%'.$value.'%');
            $likes[] = $column.' LIKE :'.$parameter.'_'.$index;
        }

        return '('.implode(' OR ', $likes).')';
    }

    private static function valueCondition(QueryBuilder $qb, ExtraFieldFilter $filter, string $column, string $parameter): string
    {
        if (1 === \count($filter->values)) {
            return (string) GridFilterApplier::predicate(
                $qb,
                new GridFilter('value', $filter->operator, $filter->values[0]),
                ['value' => $column],
                $parameter.'_0'
            );
        }

        // Several values (cn, nc, in, ni): the operator on the values joined with ";", then LIKE on each one
        $items = array_map('trim', $filter->values);
        $conditions = [(string) GridFilterApplier::predicate(
            $qb,
            new GridFilter('value', $filter->operator, implode(';', $items)),
            ['value' => $column],
            $parameter.'_0'
        )];
        foreach (array_values($items) as $index => $item) {
            $conditions[] = (string) GridFilterApplier::predicate(
                $qb,
                new GridFilter('value', 'cn', $item),
                ['value' => $column],
                $parameter.'_'.($index + 1)
            );
        }

        return '('.implode(' OR ', $conditions).')';
    }
}
