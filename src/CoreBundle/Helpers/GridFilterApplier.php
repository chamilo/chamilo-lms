<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;

/**
 * Applies jqGrid search rules to a DBAL QueryBuilder, with the semantics of getWhereClause() in
 * public/main/inc/ajax/model.ajax.php: eq/ne/lt/le/gt/ge compare as is; bw/bn append "%", ew/en prepend "%",
 * cn/nc/in/ni wrap the value in "%...%" with LIKE / NOT LIKE. As in the legacy function, "%" and "_" typed by the
 * user stay wildcards. The value is bound; the column must be in the per-grid allowlist (logical name => SQL column,
 * or a plain list of names). A rule without a field is ignored, as the legacy function did.
 */
final class GridFilterApplier
{
    private const OPERATORS = [
        'eq' => '=',
        'ne' => '<>',
        'lt' => '<',
        'le' => '<=',
        'gt' => '>',
        'ge' => '>=',
        'bw' => 'LIKE',
        'bn' => 'NOT LIKE',
        'in' => 'LIKE',
        'ni' => 'NOT LIKE',
        'ew' => 'LIKE',
        'en' => 'NOT LIKE',
        'cn' => 'LIKE',
        'nc' => 'NOT LIKE',
    ];

    /**
     * Returns the predicate for the filter (binding its value as ":$parameter"), or null for an empty field.
     *
     * @param array<int|string, string> $columns
     */
    public static function predicate(QueryBuilder $qb, GridFilter $filter, array $columns, string $parameter = 'grid_filter'): ?string
    {
        if ('' === $filter->field) {
            return null;
        }
        $sqlColumn = null;
        foreach ($columns as $logical => $sql) {
            if ((\is_int($logical) ? $sql : $logical) === $filter->field) {
                $sqlColumn = $sql;

                break;
            }
        }
        if (null === $sqlColumn) {
            throw new InvalidArgumentException('Column "'.$filter->field.'" is not allowed.');
        }

        $value = $filter->value;

        switch ($filter->operator) {
            case 'bw':
            case 'bn':
                $value .= '%';

                break;

            case 'ew':
            case 'en':
                $value = '%'.$value;

                break;

            case 'cn':
            case 'nc':
            case 'in':
            case 'ni':
                $value = '%'.$value.'%';

                break;
        }
        $qb->setParameter($parameter, $value);

        return $sqlColumn.' '.self::OPERATORS[$filter->operator].' :'.$parameter;
    }

    /**
     * @param array<int|string, string> $columns
     */
    public static function apply(QueryBuilder $qb, GridFilter $filter, array $columns, string $parameter = 'grid_filter'): QueryBuilder
    {
        $predicate = self::predicate($qb, $filter, $columns, $parameter);
        if (null !== $predicate) {
            $qb->andWhere($predicate);
        }

        return $qb;
    }
}
