<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;
use ReflectionProperty;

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
        $platform = self::connectionOf($qb)->getDatabasePlatform();
        if ('' === $value && \in_array($filter->operator, ['eq', 'ne'], true) && $platform instanceof OraclePlatform) {
            // Oracle stores the empty string as NULL, and a bound '' is NULL too: "= ''" and "<> ''" match nothing.
            return $sqlColumn.('eq' === $filter->operator ? ' IS NULL' : ' IS NOT NULL');
        }
        $qb->setParameter($parameter, $value);

        $operator = self::OPERATORS[$filter->operator];
        if (str_ends_with($operator, 'LIKE') && $platform instanceof PostgreSQLPlatform) {
            // PostgreSQL has no LIKE on a number (the grid also searches integer columns such as a status).
            $sqlColumn = 'CAST('.$sqlColumn.' AS TEXT)';
        }

        return $sqlColumn.' '.$operator.' :'.$parameter;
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

    /**
     * The connection the builder was instantiated with. QueryBuilder::getConnection() is deprecated in DBAL 3.x
     * with no public replacement, and every caller builds its QueryBuilder from the connection to query.
     */
    private static function connectionOf(QueryBuilder $qb): Connection
    {
        $property = new ReflectionProperty(QueryBuilder::class, 'connection');

        return $property->getValue($qb);
    }
}
