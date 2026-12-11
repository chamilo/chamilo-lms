<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Doctrine\Type\PostgreSqlBooleanType;
use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;

/**
 * The tables that the plugin installers describe with the DBAL schema API must be valid DDL on every platform without
 * changing a character of what MySQL/MariaDB receives. The DDL is only generated here (no database server needed), except
 * for SQLite, which runs in memory.
 */
final class PluginSchemaHelperTest extends TestCase
{
    protected function tearDown(): void
    {
        Type::overrideType(Types::BOOLEAN, BooleanType::class);
        parent::tearDown();
    }

    public function testPostgreSqlGetsZeroOneBooleanDefaultsAndIndexNamesOfItsOwn(): void
    {
        Type::overrideType(Types::BOOLEAN, PostgreSqlBooleanType::class);
        $ddl = implode(";\n", PluginSchemaHelper::toSql($this->connection('pdo_pgsql'), $this->schema()));

        // A default written as false was written as nothing at all ("SMALLINT DEFAULT  NOT NULL": a syntax error).
        $this->assertStringContainsString('active SMALLINT DEFAULT 0 NOT NULL', $ddl);
        $this->assertStringContainsString('shared SMALLINT DEFAULT 1 NOT NULL', $ddl);
        $this->assertStringNotContainsString('DEFAULT  ', $ddl);
        // The index names MySQL scopes to the table are one namespace here (with the tables): the same name on two tables.
        $this->assertStringContainsString('CREATE INDEX idx_plugin_a_idx_user ON plugin_a', $ddl);
        $this->assertStringContainsString('CREATE INDEX idx_plugin_b_idx_user ON plugin_b', $ddl);
        $this->assertStringNotContainsString('INDEX idx_user ', $ddl);
        $this->assertStringNotContainsString('ENGINE', $ddl);
    }

    public function testMariaDbReceivesExactlyTheDdlOfTheSchemaApi(): void
    {
        $connection = $this->connection('pdo_mysql');
        $schema = $this->schema();
        $expected = $this->schema()->toSql($connection->getDatabasePlatform());

        $this->assertSame($expected, PluginSchemaHelper::toSql($connection, $schema));
        $ddl = implode(";\n", $expected);
        $this->assertStringContainsString('INDEX idx_user (user_id)', $ddl);
        $this->assertStringContainsString('ENGINE = InnoDB', $ddl);
        $this->assertStringContainsString('active TINYINT(1) DEFAULT 0 NOT NULL', $ddl);
    }

    public function testCreateTableOnSqliteUsesTheIndexNameOfTheTableAndKeepsTheDefaults(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is not loaded.');
        }
        $connection = $this->connection('pdo_sqlite', ['memory' => true]);
        foreach (['plugin_a', 'plugin_b'] as $name) {
            PluginSchemaHelper::createTable($connection, $this->table($name));
        }

        $schemaManager = $connection->createSchemaManager();
        $this->assertSame(['idx_plugin_a_idx_user'], $this->indexNames($schemaManager->introspectTable('plugin_a')));
        $this->assertSame(['idx_plugin_b_idx_user'], $this->indexNames($schemaManager->introspectTable('plugin_b')));
        $connection->executeStatement('INSERT INTO plugin_a (user_id) VALUES (3)');
        $this->assertSame(['0', '1'], array_map('strval', array_values($connection->fetchAssociative('SELECT active, shared FROM plugin_a'))));
    }

    public function testAColumnAddedLaterGetsTheZeroOneBooleanDefaultOnPostgreSql(): void
    {
        Type::overrideType(Types::BOOLEAN, PostgreSqlBooleanType::class);
        $platform = $this->connection('pdo_pgsql')->getDatabasePlatform();
        $current = $this->table('plugin_a');
        $wanted = $this->table('plugin_a');
        $wanted->addColumn('recent_save', Types::BOOLEAN, ['default' => false]);
        $wanted->getColumn('shared')->setDefault(false);
        $diff = (new Comparator($platform))->compareTables($current, $wanted);

        PluginSchemaHelper::adaptDiff($diff);

        $ddl = implode(";\n", $platform->getAlterTableSQL($diff));
        // Written as false, the default was written as nothing at all ("ADD recent_save SMALLINT DEFAULT  NOT NULL").
        $this->assertStringContainsString('ADD recent_save SMALLINT DEFAULT 0 NOT NULL', $ddl);
        $this->assertStringContainsString('shared SET DEFAULT 0', $ddl);
    }

    public function testTheSessionTableOfTheSessionHandlerIsNeverCreatedNorDropped(): void
    {
        $statements = [
            'CREATE TABLE plugin_a (id SERIAL NOT NULL, PRIMARY KEY(id))',
            'CREATE TABLE php_session (sess_id VARCHAR(128) NOT NULL, PRIMARY KEY(sess_id))',
            'DROP TABLE php_session',
            'DROP TABLE plugin_a',
        ];

        $this->assertSame(
            ['CREATE TABLE plugin_a (id SERIAL NOT NULL, PRIMARY KEY(id))', 'DROP TABLE plugin_a'],
            PluginSchemaHelper::withoutSessionTable($statements)
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function connection(string $driver, array $parameters = []): Connection
    {
        return DriverManager::getConnection(['driver' => $driver, 'serverVersion' => 'pdo_mysql' === $driver ? '10.6.0-MariaDB' : '16.0'] + $parameters);
    }

    private function schema(): Schema
    {
        return new Schema([$this->table('plugin_a'), $this->table('plugin_b')]);
    }

    private function table(string $name): Table
    {
        $table = new Table($name);
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('user_id', Types::INTEGER);
        $table->addColumn('active', Types::BOOLEAN, ['default' => false]);
        $table->addColumn('shared', Types::BOOLEAN, ['default' => true]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['user_id'], 'idx_user');
        $table->addOption('engine', 'InnoDB');

        return $table;
    }

    /**
     * @return string[]
     */
    private function indexNames(Table $table): array
    {
        $names = [];
        foreach ($table->getIndexes() as $index) {
            if (!$index->isPrimary()) {
                $names[] = $index->getName();
            }
        }

        return $names;
    }
}
