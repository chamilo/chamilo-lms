<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Pins the tables the CampusConnect stores create when the plugin is installed (plugin_campusconnect_assignment and
 * plugin_campusconnect_remote_enrolment), run in a child process because DDL breaks the DAMA savepoint.
 *
 * CampusConnectDdlGolden.json is what the installer created while it ran two raw "CREATE TABLE ... ENGINE=InnoDB"
 * statements read from .sql files: the columns as the server stores them, the character set of each text column
 * (the identifiers received from the ECS are ascii_bin: compared byte by byte), the indexes, the foreign keys with their
 * ON DELETE rule, the engine and the collation. The tables are now described with the DBAL schema API so that the same
 * installer runs on PostgreSQL and SQLite; the MySQL/MariaDB result must not change. The only difference left out of the
 * comparison is the "(DC2Type:...)" column comment that the schema API writes on date columns.
 */
final class CampusConnectDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    public function testInstallCreatesTheTablesAsTheSqlFilesDid(): void
    {
        $result = self::runDdlScenario('campus_connect_install');

        $this->assertEquals(self::golden()['tables'], self::normalise($result['tables']));
        $this->assertSame([], $result['after']);
    }

    public function testInstallingTwiceKeepsTheTablesTheirRowsAndTheirKeys(): void
    {
        $result = self::runDdlScenario('campus_connect_install_twice');

        $this->assertEquals(self::golden()['tables'], self::normalise($result['tablesAfterSecondInstall']));
        $this->assertSame(self::golden()['rows'], $result['rows'], 'the second install must not recreate the tables');
        $this->assertSame('refused', $result['duplicate'], 'the unique key of the assignment must refuse a duplicate');
    }

    /**
     * @return array<string, mixed>
     */
    private static function golden(): array
    {
        $golden = json_decode((string) file_get_contents(__DIR__.'/CampusConnectDdlGolden.json'), true, 512, JSON_THROW_ON_ERROR);
        $golden['tables'] = self::normalise($golden['tables']);

        return $golden;
    }

    /**
     * @param array<string, array<string, mixed>> $tables
     *
     * @return array<string, array<string, mixed>>
     */
    private static function normalise(array $tables): array
    {
        foreach ($tables as $name => $table) {
            $table['raw'] = array_map(static fn (string $column): string => (string) preg_replace('/\|\(DC2Type:[a-z_]+\)$/', '|', $column), $table['raw']);
            sort($table['realIndexes']);
            $tables[$name] = $table;
        }

        return $tables;
    }
}
