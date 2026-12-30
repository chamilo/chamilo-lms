<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerCascadePlatform;
use Chamilo\CoreBundle\Doctrine\Schema\PortableSchemaListener;
use Chamilo\CoreBundle\Doctrine\Type\PostgreSqlBooleanType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

/**
 * Creates, updates and drops the tables of the entities of a plugin with the ORM schema tool, on any database platform
 * (the statements come from the platform of the connection), without touching the table of the session handler.
 *
 * The PdoSessionHandlerSchemaListener registered in config/services.yaml adds the php_session table to every schema the
 * tool generates, so a plain createSchema() fails because that table exists, and a plain dropSchema() deletes the
 * sessions of every user. The table is not the plugin's: its statements are left out.
 *
 * The tables a plugin describes by hand with the DBAL Schema API go through createTable() / toSql(), which apply the same
 * adaptations as the schema generated from the entities (PortableSchemaListener, which does nothing on MySQL/MariaDB): the
 * boolean columns are 0/1 SMALLINT on PostgreSQL, and the explicit index names, which MySQL scopes to the table but
 * SQLite and PostgreSQL share between all the tables, get the table name as a prefix.
 */
#[Exclude]
final class PluginSchemaHelper
{
    private const SESSION_TABLE = 'php_session';

    /**
     * @param ClassMetadata[] $metadata
     */
    public static function create(EntityManagerInterface $em, array $metadata): void
    {
        self::execute($em, (new SchemaTool($em))->getCreateSchemaSql($metadata));
    }

    /**
     * Brings the tables of the entities up to date without dropping anything.
     *
     * @param ClassMetadata[] $metadata
     */
    public static function update(EntityManagerInterface $em, array $metadata): void
    {
        self::execute($em, (new SchemaTool($em))->getUpdateSchemaSql($metadata, true));
    }

    /**
     * Drops the tables of the entities. Like SchemaTool::dropSchema(), it goes on when a statement fails (a foreign key that
     * is already gone, a table that is missing): what is to be removed may be half removed already.
     *
     * @param ClassMetadata[] $metadata
     */
    public static function drop(EntityManagerInterface $em, array $metadata): void
    {
        self::execute($em, (new SchemaTool($em))->getDropSchemaSQL($metadata), true);
    }

    /**
     * Creates a table described with the DBAL Schema API (the statements of the platform of the connection).
     */
    public static function createTable(Connection $connection, Table $table): void
    {
        $platform = $connection->getDatabasePlatform();
        $schema = new Schema([$table]);
        PortableSchemaListener::adapt($schema, $platform);

        // SchemaManager::createTable() would leave out the triggers that do the cascades on SQL Server.
        if ($platform instanceof SqlServerCascadePlatform) {
            foreach ($schema->toSql($platform) as $statement) {
                $connection->executeStatement($statement);
            }

            return;
        }

        $connection->createSchemaManager()->createTable($table);
    }

    /**
     * Applies the changes of a table (columns added or redefined, found by comparing the table with the one wanted) after
     * giving the boolean columns the default PostgreSQL needs (0/1: a default written as false was written as nothing).
     */
    public static function alterTable(Connection $connection, TableDiff $diff): void
    {
        self::adaptDiff($diff);
        $connection->createSchemaManager()->alterTable($diff);
    }

    public static function adaptDiff(TableDiff $diff): void
    {
        foreach ($diff->getAddedColumns() as $column) {
            self::writeBooleanDefaultAsNumber($column);
        }
        foreach ($diff->getModifiedColumns() as $columnDiff) {
            self::writeBooleanDefaultAsNumber($columnDiff->column);
        }
    }

    /**
     * The statements that create the tables of a hand-written schema, for the platform of the connection.
     *
     * @return string[]
     */
    public static function toSql(Connection $connection, Schema $schema): array
    {
        $platform = $connection->getDatabasePlatform();
        PortableSchemaListener::adapt($schema, $platform);

        return $schema->toSql($platform);
    }

    /**
     * @param string[] $statements
     *
     * @return string[]
     */
    public static function withoutSessionTable(array $statements): array
    {
        return array_values(array_filter(
            $statements,
            static fn (string $statement): bool => !str_contains($statement, self::SESSION_TABLE)
        ));
    }

    private static function writeBooleanDefaultAsNumber(Column $column): void
    {
        $default = $column->getDefault();
        if (!$column->getType() instanceof PostgreSqlBooleanType || null === $default || \is_int($default)) {
            return;
        }
        $column->setDefault(\in_array($default, [true, 'true', '1', 1], true) ? 1 : 0);
    }

    /**
     * @param string[] $statements
     */
    private static function execute(EntityManagerInterface $em, array $statements, bool $ignoreFailures = false): void
    {
        $connection = $em->getConnection();
        foreach (self::withoutSessionTable($statements) as $statement) {
            try {
                $connection->executeStatement($statement);
            } catch (Throwable $exception) {
                if (!$ignoreFailures) {
                    throw $exception;
                }
            }
        }
    }
}
