<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Table;

/**
 * The SQL Server platform of Chamilo (beta): creates, after the tables of a schema, the triggers that do what the
 * ON DELETE CASCADE and ON DELETE SET NULL of the other database systems do (see SqlServerCascadeTriggers). Without
 * a key marked for them the statements are the ones of SQLServerPlatform.
 */
final class SqlServerCascadePlatform extends SQLServerPlatform
{
    /**
     * Chamilo's DATETIME columns have no fraction of a second on MySQL, and the legacy code compares and prints what
     * it reads back as text ("2030-06-14 00:00:00"): DBAL's DATETIME2(6) would add ".000000" to every date.
     *
     * @param array<string, mixed> $column
     */
    public function getDateTimeTypeDeclarationSQL(array $column): string
    {
        return 'DATETIME2(0)';
    }

    /**
     * FETCH NEXT 0 ROWS is refused: an empty page skips past the end instead (see SqlServerSqlRewriter).
     *
     * @param string   $query
     * @param int|null $limit
     * @param int      $offset
     */
    protected function doModifyLimitQuery($query, $limit, $offset): string
    {
        if (0 === $limit) {
            return parent::doModifyLimitQuery($query, 1, 2147483647);
        }

        return parent::doModifyLimitQuery($query, $limit, $offset);
    }

    /**
     * The format of what DATETIME2(0) holds, which is what DBAL reads and writes for a date and time.
     */
    public function getDateTimeFormatString(): string
    {
        return 'Y-m-d H:i:s';
    }

    /**
     * @param array<Table> $tables
     *
     * @return list<string>
     */
    public function getCreateTablesSQL(array $tables): array
    {
        return array_merge(parent::getCreateTablesSQL($tables), SqlServerCascadeTriggers::createSql(array_values($tables), $this));
    }
}
