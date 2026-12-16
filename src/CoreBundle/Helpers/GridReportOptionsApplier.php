<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;

/**
 * Applies the structured grid options of a report list (what model.ajax.php hands over, see getReportGridOptions())
 * to a DBAL query. No SQL fragment is accepted: a non-empty string in where, order or limit throws.
 * - filters: GridFilter[] joined by group_operator (AND or OR); search_filter: the single GridFilter of the grid,
 *   AND-ed with them; the columns must be keys of $filterColumns;
 * - order: [column, direction], the column must be a key of $orderColumns, otherwise $fallbackOrder is used (an
 *   invalid direction means ASC); no order key, no ORDER BY;
 * - limit: [start, count], a negative value is clamped to 0.
 */
final class GridReportOptionsApplier
{
    /**
     * @param array<string, mixed>  $options
     * @param array<string, string> $filterColumns
     * @param array<string, string> $orderColumns
     */
    public static function apply(
        QueryBuilder $qb,
        array $options,
        array $filterColumns,
        array $orderColumns,
        string $fallbackOrder
    ): void {
        foreach (['where', 'order', 'limit'] as $key) {
            if (isset($options[$key]) && \is_string($options[$key]) && '' !== trim($options[$key])) {
                throw new InvalidArgumentException('The grid option "'.$key.'" is not an SQL fragment: use filters, search_filter, order and limit.');
            }
        }

        $searchFilter = $options['search_filter'] ?? null;
        if ($searchFilter instanceof GridFilter) {
            GridFilterApplier::apply($qb, $searchFilter, $filterColumns, 'grid_search');
        }
        $groupOperator = 'OR' === strtoupper((string) ($options['group_operator'] ?? 'AND')) ? 'OR' : 'AND';
        $predicates = [];
        foreach (array_values((array) ($options['filters'] ?? [])) as $index => $filter) {
            $predicate = GridFilterApplier::predicate($qb, $filter, $filterColumns, 'grid_rule_'.$index);
            if (null !== $predicate) {
                $predicates[] = $predicate;
            }
        }
        if ([] !== $predicates) {
            $qb->andWhere('('.implode(' '.$groupOperator.' ', $predicates).')');
        }

        if (\is_array($options['order'] ?? null)) {
            $column = (string) ($options['order'][0] ?? '');
            $direction = 'DESC' === strtoupper((string) ($options['order'][1] ?? '')) ? 'DESC' : 'ASC';
            (new GridOrder(isset($orderColumns[$column]) ? $column : $fallbackOrder, $direction, $orderColumns))->apply($qb);
        }

        if (\is_array($options['limit'] ?? null)) {
            $qb->setFirstResult(max(0, (int) ($options['limit'][0] ?? 0)))
                ->setMaxResults(max(0, (int) ($options['limit'][1] ?? 0)))
            ;
        }
    }
}
