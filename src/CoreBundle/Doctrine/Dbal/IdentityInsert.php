<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Writes a row that may give the value of its identity column (a restored or re-created row). SQL Server refuses it
 * unless IDENTITY_INSERT is on for the table, and allows it for one table at a time; the other database platforms take
 * the value as it is.
 */
#[Exclude]
final class IdentityInsert
{
    /**
     * @param array<string, mixed> $row the values by column name; the table name is never user input
     */
    public static function insert(Connection $connection, string $table, array $row): void
    {
        $identity = $connection->getDatabasePlatform() instanceof SQLServerPlatform
            ? $connection->fetchOne('SELECT name FROM sys.identity_columns WHERE object_id = OBJECT_ID(?)', [$table])
            : false;
        if (false === $identity || !\array_key_exists((string) $identity, $row)) {
            $connection->insert($table, $row);

            return;
        }

        $connection->executeStatement('SET IDENTITY_INSERT '.$table.' ON');

        try {
            $connection->insert($table, $row);
        } finally {
            $connection->executeStatement('SET IDENTITY_INSERT '.$table.' OFF');
        }
    }
}
