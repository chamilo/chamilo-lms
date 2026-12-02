<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * Turns the restricted option format of Database::parse_conditions() into predicates on a DBAL QueryBuilder.
 *
 * Supported options: 'where' => ['<terms>' => value(s)], 'order' => 'col [asc|desc], ...', 'limit' => 'n' | 'offset,n'.
 * A where key holds one or more terms joined by AND / OR (case-insensitive, optional leading connector), each term
 * being "column OP ?" with OP one of = <> < <= > >= LIKE, NOT LIKE, IN (array value), or "column IS [NOT] NULL".
 * "IN (?)" takes a whole list; "IN (?, ?, ?)" takes one scalar value per placeholder. LIKE terms accept the legacy wildcard forms ('%?%', '?%', '%?', quoted or not). Values are always bound:
 * one value per "?" placeholder, given as a scalar or as a list (a list for IN is the whole IN list).
 *
 * The caller must give a column allowlist (logical name => SQL column, or a plain list of names). Anything not
 * understood, or any column outside the allowlist, throws InvalidArgumentException: nothing is ever spliced.
 *
 * Differences from the legacy parser: several where keys are joined with AND (legacy concatenated them without a
 * connector, producing invalid SQL) and a falsy value (0, '0') is bound as is instead of being turned into NULL.
 */
final class ConditionOptionsAdapter
{
    private const TERM_PATTERN = '/^\s*(?<col>[A-Za-z_][A-Za-z0-9_.]*)\s+(?:(?<null>IS\s+(?:NOT\s+)?NULL)|(?<op>NOT\s+LIKE|LIKE|<>|<=|>=|=|<|>|IN)\s*(?<operand>.+?))\s*$/is';
    private const OPERAND_PATTERN = '/^\'?(?<pre>%?)\?(?<post>%?)\'?$/';
    private const IN_OPERAND_PATTERN = '/^\(\s*\'?\?\'?(?:\s*,\s*\'?\?\'?)*\s*\)$/';

    private int $counter = 0;

    /**
     * @param array<string, mixed>      $options
     * @param array<int|string, string> $columns allowlist: logical name => SQL column (or list of names)
     */
    public function apply(QueryBuilder $qb, array $options, array $columns, string $parameterPrefix = 'cond'): QueryBuilder
    {
        $columns = self::normalizeColumns($columns);

        foreach ($options as $type => $data) {
            if (!$data) {
                continue;
            }

            switch (strtolower((string) $type)) {
                case 'where':
                    if (!\is_array($data)) {
                        throw new InvalidArgumentException('"where" must be an array.');
                    }
                    foreach ($data as $key => $value) {
                        $qb->andWhere($this->buildWhere($qb, (string) $key, $value, $columns, $parameterPrefix));
                    }

                    break;

                case 'order':
                    $this->applyOrder($qb, (string) $data, $columns);

                    break;

                case 'limit':
                    $this->applyLimit($qb, (string) $data);

                    break;

                default:
                    throw new InvalidArgumentException('Unsupported option "'.$type.'".');
            }
        }

        return $qb;
    }

    /**
     * @param array<int|string, string> $columns
     *
     * @return array<string, string>
     */
    private static function normalizeColumns(array $columns): array
    {
        $result = [];
        foreach ($columns as $logical => $sql) {
            $result[\is_int($logical) ? $sql : $logical] = $sql;
        }

        return $result;
    }

    /**
     * @param array<string, string> $columns
     */
    private function buildWhere(QueryBuilder $qb, string $key, mixed $value, array $columns, string $prefix): string
    {
        $parts = preg_split('/\s+(AND|OR)\s+/i', ' '.trim($key), -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts || [] === $parts) {
            throw new InvalidArgumentException('Unparseable condition.');
        }
        // A leading connector ("AND a = ?") leaves an empty first chunk: drop it.
        $first = trim($parts[0]);
        if ('' === $first && isset($parts[1]) && 1 === preg_match('/^(AND|OR)$/i', $parts[1])) {
            if ('OR' === strtoupper($parts[1])) {
                // The keys are joined with AND: a leading OR would silently change its meaning.
                throw new InvalidArgumentException('A leading OR connector is not supported.');
            }
            array_shift($parts);
            array_shift($parts);
        }

        // A single "IN (?)" placeholder takes the whole array as its list.
        $singleIn = 1 === substr_count($key, '?') && 1 === preg_match('/\sIN\s*\(/i', $key);
        $values = \is_array($value) && !$singleIn ? array_values($value) : [$value];
        $sql = '';
        $used = 0;
        $total = \count($parts);
        for ($i = 0; $i < $total; $i += 2) {
            $connector = 0 === $i ? '' : ' '.strtoupper($parts[$i - 1]).' ';
            $term = $this->buildTerm($qb, $parts[$i], $values, $used, $columns, $prefix);
            $sql .= $connector.$term;
        }
        // Pure IS [NOT] NULL keys carry no placeholder: their value (legacy: true) is ignored.
        if (0 !== substr_count($key, '?') && $used !== \count($values)) {
            throw new InvalidArgumentException('The number of values does not match the number of placeholders.');
        }

        return '('.$sql.')';
    }

    /**
     * @param array<int, mixed>     $values
     * @param array<string, string> $columns
     */
    private function buildTerm(QueryBuilder $qb, string $term, array $values, int &$used, array $columns, string $prefix): string
    {
        if (1 !== preg_match(self::TERM_PATTERN, $term, $m)) {
            throw new InvalidArgumentException('Unparseable condition term.');
        }
        if (!isset($columns[$m['col']])) {
            throw new InvalidArgumentException('Column "'.$m['col'].'" is not allowed.');
        }
        $column = $columns[$m['col']];

        if (isset($m['null']) && '' !== $m['null']) {
            return $column.' '.strtoupper(preg_replace('/\s+/', ' ', $m['null']));
        }

        $op = strtoupper(preg_replace('/\s+/', ' ', $m['op']));
        $operand = $m['operand'];
        $name = $prefix.'_'.(++$this->counter);

        if ('IN' === $op) {
            if (1 !== preg_match(self::IN_OPERAND_PATTERN, $operand)) {
                throw new InvalidArgumentException('IN needs a "(?)" or "(?, ?, ...)" operand.');
            }
            $placeholders = substr_count($operand, '?');
            if ($placeholders > 1) {
                $list = \array_slice($values, $used, $placeholders);
                if (\count($list) !== $placeholders) {
                    throw new InvalidArgumentException('IN needs one value per placeholder.');
                }
                foreach ($list as $item) {
                    if (\is_array($item) || \is_object($item) || null === $item) {
                        throw new InvalidArgumentException('IN needs scalar values.');
                    }
                }
                $used += $placeholders;
                $qb->setParameter($name, $list, self::arrayType($list));

                return $column.' IN (:'.$name.')';
            }
            if (!\array_key_exists($used, $values) || !\is_array($values[$used]) || [] === $values[$used]) {
                throw new InvalidArgumentException('IN needs a non-empty array value.');
            }
            $list = array_values($values[$used]);
            ++$used;
            $qb->setParameter($name, $list, self::arrayType($list));

            return $column.' IN (:'.$name.')';
        }

        if (1 !== preg_match(self::OPERAND_PATTERN, $operand, $o)) {
            throw new InvalidArgumentException('Unsupported operand "'.$operand.'".');
        }
        $wild = '' !== $o['pre'] || '' !== $o['post'];
        if ($wild && !\in_array($op, ['LIKE', 'NOT LIKE'], true)) {
            throw new InvalidArgumentException('Wildcards are only allowed with LIKE.');
        }
        if (!\array_key_exists($used, $values) || \is_array($values[$used]) || \is_object($values[$used])) {
            throw new InvalidArgumentException('Missing or non-scalar value for a placeholder.');
        }
        $bound = $wild ? $o['pre'].(string) $values[$used].$o['post'] : $values[$used];
        ++$used;
        $qb->setParameter($name, $bound);

        return $column.' '.$op.' :'.$name;
    }

    /**
     * @param array<int, mixed> $list
     */
    private static function arrayType(array $list): int
    {
        foreach ($list as $item) {
            if (!\is_int($item)) {
                return ArrayParameterType::STRING;
            }
        }

        return ArrayParameterType::INTEGER;
    }

    /**
     * @param array<string, string> $columns
     */
    private function applyOrder(QueryBuilder $qb, string $order, array $columns): void
    {
        foreach (explode(',', $order) as $element) {
            $bits = array_values(array_filter(explode(' ', $element), static fn (string $s): bool => '' !== $s));
            if ([] === $bits || \count($bits) > 2) {
                throw new InvalidArgumentException('Unparseable order element.');
            }
            if (!isset($columns[$bits[0]])) {
                throw new InvalidArgumentException('Column "'.$bits[0].'" is not allowed.');
            }
            // Legacy behaviour: DESC unless an explicit asc is given.
            $direction = isset($bits[1]) && 'asc' === strtolower($bits[1]) ? 'ASC' : 'DESC';
            $qb->addOrderBy($columns[$bits[0]], $direction);
        }
    }

    private function applyLimit(QueryBuilder $qb, string $limit): void
    {
        $bits = explode(',', $limit);
        if (\count($bits) > 2) {
            throw new InvalidArgumentException('Unparseable limit.');
        }
        foreach ($bits as $bit) {
            if (1 !== preg_match('/^\s*\d+\s*$/', $bit)) {
                throw new InvalidArgumentException('The limit must be numeric.');
            }
        }
        if (2 === \count($bits)) {
            $qb->setFirstResult((int) $bits[0]);
            $qb->setMaxResults((int) $bits[1]);

            return;
        }
        $qb->setMaxResults((int) $bits[0]);
    }
}
