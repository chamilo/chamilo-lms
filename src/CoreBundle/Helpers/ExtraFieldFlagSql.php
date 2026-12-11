<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The condition "this extra field value is the flag 1", for a value column stored as text.
 *
 * MySQL/MariaDB compare the text with the number 1 (so "1abc" counts, a historical quirk the catalogue and the
 * data-privacy queries rely on). PostgreSQL has no text = integer operator, and SQLite compares by storage class, so
 * the other platforms compare with the text '1'.
 */
#[Exclude]
final class ExtraFieldFlagSql
{
    /**
     * @param string $column a plain or qualified column name written by the developer (never user input)
     */
    public static function isOne(Connection $connection, string $column): string
    {
        return $column.($connection->getDatabasePlatform() instanceof MySQLPlatform ? ' = 1' : " = '1'");
    }
}
