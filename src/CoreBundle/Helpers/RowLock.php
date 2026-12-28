<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The pessimistic row lock clause of a raw SELECT, per database platform.
 *
 * MySQL/MariaDB and PostgreSQL lock the selected rows with "FOR UPDATE". SQLite has no row locks (a write transaction
 * locks the whole database) and SQL Server uses table hints, so they get no clause. PostgreSQL refuses to lock the
 * nullable side of an outer join, so the caller names the alias of the table it really wants to lock ($of): MySQL and
 * MariaDB keep the plain clause, as before.
 */
#[Exclude]
final class RowLock
{
    /**
     * The clause to append to a SELECT statement, with its leading space (an empty string when the platform has none).
     *
     * @param string $of the alias (or table) to lock when the SELECT has an outer join; a plain identifier
     */
    public static function forUpdate(Connection $connection, string $of = ''): string
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof SqlitePlatform || $platform instanceof SQLServerPlatform) {
            return '';
        }
        if ('' !== $of && $platform instanceof PostgreSQLPlatform && 1 === preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $of)) {
            return ' FOR UPDATE OF '.$of;
        }

        return ' FOR UPDATE';
    }

    /**
     * " LIMIT n" followed by the lock clause. Oracle (beta) refuses to lock a limited query, so a locked read is not
     * limited there: the caller must accept more rows than the limit (it reads the first one, or checks the count).
     *
     * @param string $lock what forUpdate() returned, or an empty string for a read without lock
     */
    public static function limit(Connection $connection, int $rows, string $lock): string
    {
        if ('' !== $lock && $connection->getDatabasePlatform() instanceof OraclePlatform) {
            return $lock;
        }

        return ' LIMIT '.$rows.$lock;
    }
}
