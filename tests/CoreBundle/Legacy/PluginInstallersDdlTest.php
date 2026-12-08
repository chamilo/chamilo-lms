<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Pins the schema work of the small plugin installers and uninstallers (LearningCalendar, CourseLegal, Justification,
 * Dictionary, PENS, Redirection, Tour, MigrationMoodle, EmbedRegistry, CStudio) and of the column probes of GradingElectronic and of the pending
 * exercises page, run in a child process because DDL breaks the DAMA savepoint.
 *
 * PluginInstallersDdlGolden.json holds the tables (columns as the server stores them, indexes, foreign keys, engine,
 * collation) that each installer created before it used the DBAL schema API. One difference is known and left out of
 * the comparison on purpose (see schemaOf()): the date and datetime columns that the schema API creates carry a
 * "(DC2Type:...)" column comment, which the former raw statements did not write. Another one is declared in golden():
 * Redirection and Tour named a character set but no collation (so they got the server's default one for it), the schema API
 * gives such a table the utf8mb4_unicode_ci collation of every other table of the platform. A third: the CStudio columns once
 * declared TINYINT (display width 4) are tinyint(1), the width of a boolean column (the display width of an integer cannot be
 * declared, the storage and the range are the same).
 */
final class PluginInstallersDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    #[DataProvider('installers')]
    public function testFreshInstallCreatesTheTablesWithTheSameColumns(string $installer): void
    {
        $result = self::runDdlScenario('installer_install', $installer);

        $this->assertEquals(self::golden()[$installer]['tables'], self::schemaOf($result['tables']));
    }

    #[DataProvider('installers')]
    public function testInstallingOverExistingTablesKeepsTheirSchemaAndRows(string $installer): void
    {
        $result = self::runDdlScenario('installer_install_twice', $installer);

        $this->assertEquals(self::golden()[$installer]['tables'], self::schemaOf($result['tablesAfterSecondInstall']));
        $this->assertEquals(array_fill_keys(array_keys(self::golden()[$installer]['rows']), 1), $result['rows']);
    }

    #[DataProvider('installers')]
    public function testUninstallDropsTheTablesAndToleratesTheirAbsence(string $installer): void
    {
        $result = self::runDdlScenario('installer_uninstall', $installer);

        $this->assertSame(self::golden()[$installer]['tablesBeforeUninstall'], $result['before']);
        $this->assertSame(self::golden()[$installer]['tablesAfterUninstall'] ?? [], $result['after']);
        $this->assertSame(self::golden()[$installer]['tablesAfterUninstall'] ?? [], $result['afterTwice']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function installers(): array
    {
        $names = array_values(array_filter(array_keys(self::golden()), static fn (string $name): bool => !str_starts_with($name, '_')));

        return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
    }

    public function testCStudioHealthCheckAddsTheMissingColumnsAndCreatesTheMissingTables(): void
    {
        $result = self::runDdlScenario('cstudio_control_new');
        $golden = self::golden()['_cstudio_control'];

        $this->assertSame($golden['added'], $result['added']);
        $this->assertSame([], $result['again'], 'a second pass has nothing left to add');
        $this->assertEquals(self::schemaOf($golden['tables']), self::schemaOf($result['tables']));
        $this->assertSame($golden['rows'], $result['rows'], 'the rows of the table survive the new columns');
        $this->assertSame(['created' => false, 'resultAdded' => true], $result['logsWithoutResult']);
        $this->assertSame(['created' => true, 'resultAdded' => false], $result['logsMissing']);
        $this->assertSame(['created' => false, 'resultAdded' => false], $result['logsAgain']);
    }

    public function testCStudioAddsTheResultColumnOfAnExistingLogsTableAsItDidBefore(): void
    {
        $result = self::runDdlScenario('cstudio_logs_new_column');

        $this->assertSame(['created' => false, 'resultAdded' => true], $result['created']);
        $this->assertEquals(self::schemaOf(['t' => self::golden()['_cstudio_logs_result_column']])['t'], self::schemaOf(['t' => $result['table']])['t']);
    }

    public function testEmbedRegistryAccessEventKeepsKeepingTheColumnsTheTableHas(): void
    {
        $result = self::runDdlScenario('embed_registry_access_event');
        $golden = self::golden()['_embed_access'];

        // The row is written with the real column of the table (session_id): the plugin used to name it access_session_id,
        // which the table does not have, and the insert failed on the NOT NULL column left without value.
        $this->assertSame($golden['columns'], $result['columns']);
        $this->assertSame('', $result['log']);
        $this->assertSame(1, $result['added']);
        $this->assertSame(
            [['access_user_id' => 1, 'c_id' => 5, 'access_tool' => 'plugin_EmbedRegistry', 'session_id' => 7, 'user_ip' => '127.0.0.1']],
            $result['rows']
        );
    }

    public function testMigrationMoodleInstallAndUninstallScriptsCreateAndDropTheTables(): void
    {
        $result = self::runDdlScenario('migration_moodle_scripts');

        $this->assertSame(['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'], $result['afterInstall']);
        $this->assertSame(["FK_TASK (task_id) -> plugin_migrationmoodle_task (id) onDelete='CASCADE'"], $result['foreignKeys']);
        $this->assertSame([], $result['afterUninstall']);
    }

    public function testMigrationMoodleScriptsCreateAndRemoveTheMoodlePasswordExtraField(): void
    {
        $result = self::runDdlScenario('migration_moodle_full_scripts');

        // The scripts looked the field up by a property that the ExtraField entity does not have (extraFieldType: it is
        // itemType) and aborted before creating anything.
        $this->assertSame('', $result['installOutput']);
        $this->assertSame(
            [['item_type' => 1, 'value_type' => 1, 'variable' => 'moodle_password', 'display_text' => 'Moodle password']],
            $result['fieldsAfterInstall']
        );
        $this->assertSame(['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'], $result['tablesAfterInstall']);
        $this->assertSame(1, $result['fieldCountAfterSecondRun'], 'a second run must find the field it created');

        $this->assertGreaterThan(0, $result['fieldId']);
        $this->assertSame($result['fieldId'], $result['subscriberFieldId'], 'the login subscriber must find the field');

        $this->assertSame('', $result['uninstallOutput']);
        $this->assertSame(0, $result['fieldsAfterUninstall']);
        $this->assertSame(0, $result['valuesAfterUninstall'], 'the values of the field go with it');
        $this->assertSame([], $result['tablesAfterUninstall']);
    }

    public function testGradingElectronicReadsTheColumnNamesOfATable(): void
    {
        $result = self::runDdlScenario('grading_electronic_columns');

        foreach (['extra_field_values', 'user'] as $table) {
            $this->assertSame($result[$table]['expected'], $result[$table]['actual']);
            $this->assertTrue($result[$table]['allTrue']);
        }
        $this->assertSame([], $result['missing']);
    }

    public function testLearningCalendarEventsScriptProbesTablesByExactName(): void
    {
        $result = self::runDdlScenario('learning_calendar_table_probe');

        $this->assertTrue($result['existing']);
        $this->assertFalse($result['missing']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function golden(): array
    {
        $golden = json_decode((string) file_get_contents(__DIR__.'/PluginInstallersDdlGolden.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($golden as $name => $installer) {
            if (str_starts_with($name, '_')) {
                continue;
            }
            $golden[$name]['tables'] = self::schemaOf($installer['tables']);
            if (\in_array($name, ['redirection', 'tour'], true)) {
                foreach ($golden[$name]['tables'] as $table => $schema) {
                    $golden[$name]['tables'][$table]['collation'] = 'utf8mb4_unicode_ci';
                }
            }
        }

        return $golden;
    }

    /**
     * @param array<string, array<string, mixed>> $tables
     *
     * @return array<string, array<string, mixed>>
     */
    private static function schemaOf(array $tables): array
    {
        $schema = [];
        foreach ($tables as $name => $table) {
            $table = array_intersect_key($table, array_flip(['raw', 'indexes', 'foreignKeys', 'engine', 'collation']));
            $table['raw'] = array_map(static fn (string $column): string => str_replace('|tinyint(4)|', '|tinyint(1)|', (string) preg_replace('/\|\(DC2Type:[a-z_]+\)$/', '|', $column)), $table['raw']);
            $schema[$name] = $table;
        }

        return $schema;
    }
}
