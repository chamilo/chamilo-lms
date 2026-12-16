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
     * @param array<Table> $tables
     *
     * @return list<string>
     */
    public function getCreateTablesSQL(array $tables): array
    {
        return array_merge(parent::getCreateTablesSQL($tables), SqlServerCascadeTriggers::createSql(array_values($tables), $this));
    }
}
