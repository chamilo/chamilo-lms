<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The condition "this extra field value is the flag 1", for a value column stored as text.
 *
 * MySQL/MariaDB compare the text with the number 1 (so "1abc" counts, a historical quirk the catalogue and the
 * data-privacy queries rely on). PostgreSQL has no text = integer operator, and SQLite compares by storage class, so
 * the other platforms compare with the text '1'. Oracle stores the text as a CLOB, which only LIKE can compare.
 */
#[Exclude]
final class ExtraFieldFlagSql
{
    /**
     * @param string $column a plain or qualified column name written by the developer (never user input)
     */
    public static function isOne(Connection $connection, string $column): string
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof OraclePlatform) {
            return $column." LIKE '1'";
        }

        return $column.($platform instanceof MySQLPlatform ? ' = 1' : " = '1'");
    }
}
