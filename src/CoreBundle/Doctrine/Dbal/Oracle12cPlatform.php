<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;

/**
 * Oracle (beta): DBAL's platform cuts every identifier to 30 characters, the limit of Oracle 12.1 and older. Since
 * 12.2 an identifier can have 128 bytes, and Chamilo supports Oracle 12.2 and newer only: with 30, table names of
 * exactly that length shared their sequence and trigger, and the ORM's long aliases lost their first letter.
 */
final class Oracle12cPlatform extends OraclePlatform
{
    /**
     * The option of a unique index: the nullable columns that take a row out of the index when one of them is NULL.
     */
    public const NULLS_DISTINCT = 'chamilo_nulls_distinct';

    /**
     * @param Table|string $table
     */
    public function getCreateIndexSQL(Index $index, $table): string
    {
        if (!$index->hasOption(self::NULLS_DISTINCT)) {
            return parent::getCreateIndexSQL($index, $table);
        }

        $filled = implode(' AND ', array_map(
            static fn (string $column): string => $column.' IS NOT NULL',
            $index->getOption(self::NULLS_DISTINCT)
        ));
        $keys = array_map(
            static fn (string $column): string => 'CASE WHEN '.$filled.' THEN '.$column.' END',
            $index->getQuotedColumns($this)
        );

        return 'CREATE UNIQUE INDEX '.$index->getQuotedName($this).' ON '
            .($table instanceof Table ? $table->getQuotedName($this) : $table).' ('.implode(', ', $keys).')';
    }

    public function getMaxIdentifierLength(): int
    {
        return 128;
    }

    /**
     * DBAL wraps a SELECT in a ROWNUM query and leaves anything else as it is, so the limit that Database::addLimit('', ..)
     * asks for, a fragment to append to a statement written by hand, was dropped. Oracle 12.1 and newer has the clause.
     *
     * @param string   $query
     * @param int|null $limit
     * @param int      $offset
     */
    protected function doModifyLimitQuery($query, $limit, $offset): string
    {
        if (1 === preg_match('/^\s*SELECT/i', $query) || (null === $limit && $offset <= 0)) {
            return parent::doModifyLimitQuery($query, $limit, $offset);
        }

        return $query.' OFFSET '.max(0, $offset).' ROWS'.(null === $limit ? '' : ' FETCH NEXT '.$limit.' ROWS ONLY');
    }

    /**
     * DBAL's trigger keeps the sequence ahead of an id that is inserted by hand by calling NEXTVAL until it reaches that
     * id: a fixture row with an id of a billion made one insert run for hours. The catch up is bounded; a row with an
     * id further away than that leaves the sequence where it is.
     *
     * @param string $name
     * @param string $table
     * @param int    $start
     *
     * @return list<string>
     */
    public function getCreateAutoincrementSql($name, $table, $start = 1)
    {
        return array_map(
            static fn (string $sql): string => str_replace(
                ['last_Sequence NUMBER;', 'WHILE (last_InsertID > last_Sequence) LOOP', 'END LOOP;'],
                ['last_Sequence NUMBER; last_Steps NUMBER := 0;', 'WHILE (last_InsertID > last_Sequence AND last_Steps < 1000) LOOP last_Steps := last_Steps + 1;', 'END LOOP;'],
                $sql
            ),
            parent::getCreateAutoincrementSql($name, $table, $start)
        );
    }
}
