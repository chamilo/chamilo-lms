<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;

/**
 * A jqGrid sort: one column from a per-grid allowlist and ASC or DESC, nothing else.
 */
final class GridOrder
{
    public readonly string $direction;

    public readonly string $sqlColumn;

    /**
     * @param array<int|string, string> $columns allowlist: logical name => SQL column (or a list of names)
     */
    public function __construct(
        public readonly string $column,
        string $direction,
        array $columns,
    ) {
        $direction = strtoupper($direction);
        if (!\in_array($direction, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('The direction must be ASC or DESC.');
        }
        $this->direction = $direction;

        $allowed = false;
        foreach ($columns as $logical => $sql) {
            if ((\is_int($logical) ? $sql : $logical) === $column) {
                $allowed = true;

                break;
            }
        }
        if (!$allowed) {
            throw new InvalidArgumentException('Column "'.$column.'" is not allowed.');
        }
        $this->sqlColumn = $columns[$column] ?? $column;
    }

    public function apply(QueryBuilder $qb): QueryBuilder
    {
        return $qb->addOrderBy($this->sqlColumn, $this->direction);
    }
}
