<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Pins the schema work of the BuyCourses plugin (install(), update(), uninstall() and the table probes), run in a child
 * process because DDL breaks the DAMA savepoint.
 *
 * BuyCoursesDdlGolden.json holds the schema (as the server stores it: column types, defaults, indexes, foreign keys,
 * engine, collation) that the installer produced before it used the DBAL schema API, column by column, so a change of
 * a definition shows up as a diff of one column.
 *
 * One difference is known and left out of the comparison on purpose (see schemaOf()): the datetime columns that the schema
 * API creates carry the "(DC2Type:datetime)" column comment, which the former raw statements did not write, and the invoices
 * year column, once declared int(4) unsigned, is int(10) unsigned (the display width of an integer cannot be declared).
 */
final class BuyCoursesDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    /**
     * @var array<string, mixed>
     */
    private static array $golden;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $golden = json_decode((string) file_get_contents(__DIR__.'/BuyCoursesDdlGolden.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['install', 'update_recreates_tables', 'upgrade_missing_columns', 'upgrade_legacy_types', 'upgrade_noop'] as $key) {
            $golden[$key] = self::schemaOf($golden[$key]);
        }
        $golden['install_over_old_global_config'] = self::schemaOf(['t' => $golden['install_over_old_global_config']])['t'];
        self::$golden = $golden;
    }

    public static function tearDownAfterClass(): void
    {
        // The other BuyCourses tests expect the plugin tables to be there: leave an installed plugin, as they find it.
        self::runDdlScenario('buycourses_install');
        parent::tearDownAfterClass();
    }

    public function testFreshInstallCreatesEveryTableWithTheSameColumns(): void
    {
        $result = self::runDdlScenario('buycourses_install');

        $this->assertEquals(self::$golden['install'], self::schemaOf($result['tables']));
        $this->assertEquals(self::$golden['rows'], $result['rows']);
    }

    public function testInstallingTwiceKeepsTheSchemaAndSeedsNothingTwice(): void
    {
        $result = self::runDdlScenario('buycourses_install_twice');

        $this->assertEquals(self::$golden['install'], self::schemaOf($result['tablesAfterSecondInstall']));
        $this->assertEquals(self::$golden['rows'], $result['rowsAfterSecondInstall']);
    }

    public function testUpdateRecreatesTheTablesThatTheSchemaScriptDoesNotCreate(): void
    {
        $result = self::runDdlScenario('buycourses_update_recreates_tables');

        $this->assertEquals(
            array_replace(self::$golden['install'], self::$golden['update_recreates_tables']),
            self::schemaOf($result['tables'])
        );
        $this->assertEquals(self::$golden['rows'], $result['rows']);
    }

    public function testUpdateSeedsTheRedsysAccountWhenItRecreatesTheTableInStrictMode(): void
    {
        $result = self::runDdlScenario('buycourses_update_recreates_redsys');

        $this->assertStringContainsString('STRICT_TRANS_TABLES', $result['sqlMode'], 'the point of the test is the strict mode');
        $this->assertNull($result['error']);
        // One row, with every NOT NULL column given a value (the same seed as database.php).
        $this->assertSame(
            [[
                'merchantcode' => '',
                'terminal' => '',
                'currency' => '',
                'kc' => '',
                'url_redsys' => 'https://sis.redsys.es/sis/realizarPago',
                'url_redsys_sandbox' => 'https://sis-t.redsys.es:25443/sis/realizarPago',
                'sandbox' => 1,
            ]],
            $result['rows']
        );
    }

    public function testUpdateAddsTheColumnsAndTheIndexMissingFromAnOlderInstall(): void
    {
        $result = self::runDdlScenario('buycourses_upgrade_missing_columns');

        // The scenario took 103 columns and the coupon index away: the old upgrade had to put all of them back.
        $this->assertCount(\count(self::$golden['dropped_columns']), $result['dropped']);
        $this->assertSame(self::$golden['dropped_columns'], $result['dropped']);
        $this->assertEquals(
            array_replace(self::$golden['install'], self::$golden['upgrade_missing_columns']),
            self::schemaOf($result['tables'])
        );
        $this->assertEquals(self::$golden['rows'], $result['rows']);
    }

    public function testUpdateBringsTheLegacyColumnTypesToTheCurrentOnes(): void
    {
        $result = self::runDdlScenario('buycourses_upgrade_legacy_types');

        $this->assertNotSame(self::schemaOf($result['before']), self::schemaOf($result['tables']));
        $this->assertEquals(
            array_replace(self::$golden['install'], self::$golden['upgrade_legacy_types']),
            self::schemaOf($result['tables'])
        );
    }

    public function testUpdateConvertsTheDeliveredCounterOfAnOlderInstallToAnInteger(): void
    {
        $result = self::runDdlScenario('buycourses_upgrade_legacy_types');

        $this->assertStringStartsWith('varchar', self::deliveredOf($result['before']), 'the starting point is the old VARCHAR column');
        $this->assertSame('int(11)', self::deliveredOf($result['tables']));
        // The stored counter survives the conversion, a value that is not a number counts as nothing delivered.
        $this->assertEquals(['OLD0' => 3, 'OLD1' => 0], $result['delivered']);
    }

    public function testTheSchemaOfTheClassDeclaresTheDeliveredCounterAsAnInteger(): void
    {
        // The coupon table is created by database.php (INT); the declaration of the class must say the same.
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/BuyCourses/src/buy_course_plugin.class.php');

        $this->assertStringContainsString("'delivered' => [Types::INTEGER, []],", $source);
        $this->assertStringNotContainsString("'delivered' => self::stringColumn", $source);
    }

    /**
     * @param array<string, array{raw: list<string>}> $tables
     */
    private static function deliveredOf(array $tables): string
    {
        foreach ($tables['plugin_buycourses_coupon']['raw'] as $line) {
            if (str_starts_with($line, 'delivered|')) {
                return explode('|', $line)[1];
            }
        }

        return '';
    }

    public function testUpdateConvertsTheUtf8mb3TablesOfAnOlderInstallToUtf8mb4(): void
    {
        $result = self::runDdlScenario('buycourses_upgrade_utf8mb3');

        // The starting point is a real old install: every table and every text column is utf8mb3.
        $this->assertSame(['utf8mb3_unicode_ci'], array_values(array_unique($result['charsetsBefore'])));
        $this->assertSame(['utf8mb3_unicode_ci'], array_values(array_unique(array_column($result['before'], 'collation'))));

        // Every text column and every table default is utf8mb4_unicode_ci afterwards...
        $this->assertSame(['utf8mb4_unicode_ci'], array_values(array_unique($result['charsetsAfter'])));
        $this->assertSame(array_keys($result['charsetsBefore']), array_keys($result['charsetsAfter']));
        $this->assertSame(['utf8mb4_unicode_ci'], array_values(array_unique(array_column($result['tables'], 'collation'))));

        // ...and nothing else changed: same column types, defaults, indexes and foreign keys, in the same order.
        foreach ($result['before'] as $name => $before) {
            $this->assertSame($before['raw'], $result['tables'][$name]['raw'], $name);
            $this->assertSame($before['indexes'], $result['tables'][$name]['indexes'], $name);
            $this->assertSame($before['foreignKeys'], $result['tables'][$name]['foreignKeys'], $name);
        }

        // The stored text was converted, and a 4-byte character fits now.
        $this->assertSame([['code' => 'ÉTÉ-ñ']], $result['rows']);
        $this->assertSame([['subject' => 'Rappel été', 'body' => 'Corps ñ']], $result['reminders']);
        $this->assertSame('PROMO-😀', $result['emoji']);

        // utf8mb4 costs 4 bytes a character in an index key: the longest key stays far under the 3072 bytes InnoDB accepts.
        $this->assertLessThan(3072, $result['maxIndexBytes']);

        // Nothing left to convert: a second update() sends no ALTER TABLE to the server.
        $this->assertSame(0, $result['alterStatementsInSecondRun']);
        $this->assertEquals($result['tables'], $result['tablesAfterSecondRun']);
    }

    public function testSchemaScriptAddsTheMissingInfoEmailExtraColumnAsNullable(): void
    {
        $result = self::runDdlScenario('buycourses_install_over_old_global_config');

        // database.php adds it (nullable) before update() would have added it NOT NULL.
        $this->assertEquals(self::$golden['install_over_old_global_config'], self::schemaOf(['t' => $result['table']])['t']);
        $this->assertContains('info_email_extra|text|YES|NULL||', $result['table']['raw']);
    }

    public function testUpdateChangesNothingOnAnUpToDateInstall(): void
    {
        $result = self::runDdlScenario('buycourses_upgrade_noop');

        $this->assertEquals(self::schemaOf($result['before']), self::schemaOf($result['tables']));
        $this->assertEquals(self::$golden['install'], self::schemaOf($result['tables']));
    }

    public function testRecurringIpnLogTableIsTheOneTheEndpointUsedToCreate(): void
    {
        $result = self::runDdlScenario('buycourses_recurring_ipn_log');

        $this->assertEquals(self::schemaOf(['t' => $result['old']])['t'], self::schemaOf(['t' => $result['new']])['t']);
        $this->assertContains('uniq_event_key', array_map(static fn (string $i): string => explode(' ', $i)[1], $result['new']['indexes']));
        $this->assertSame(1, $result['rows'], 'creating it again must keep the rows');
    }

    public function testUninstallDropsEveryPluginTableAndToleratesTheirAbsence(): void
    {
        $result = self::runDdlScenario('buycourses_uninstall');

        // The recurring IPN log is created by the IPN endpoint, not by the install: it must go too.
        $expected = array_merge(array_keys(self::$golden['install']), ['plugin_buycourses_recurring_ipn_log']);
        sort($expected);
        $before = $result['before'];
        sort($before);
        $this->assertSame($expected, $before);
        $this->assertSame([], $result['after']);
        $this->assertSame([], $result['afterTwice']);
    }

    public function testTableProbeRemembersItsAnswerAndMatchesTheExactName(): void
    {
        $result = self::runDdlScenario('buycourses_has_plugin_table');

        $this->assertFalse($result['missing']);
        $this->assertFalse($result['createdButCached']);
        $this->assertTrue($result['createdAfterReset']);
        $this->assertFalse($result['wildcardNeighbour'], 'plugin_buycourses_audi_ must not count as plugin_buycourses_audit');
        $this->assertFalse($result['reminderBefore']);
        $this->assertTrue($result['reminderAfterCreation'], 'a table the plugin has just created must not stay "missing" in the probe');
    }

    public function testBtcPayTableIsCreatedWithItsSingleRowAndLeftAlone(): void
    {
        $result = self::runDdlScenario('buycourses_btcpay_table');

        $this->assertSame(self::$golden['install']['plugin_buycourses_btcpay_account']['raw'], $result['table']['raw']);
        $this->assertSame('utf8mb4_unicode_ci', $result['table']['collation']);
        $this->assertSame(['PRIMARY PRIMARY (id)'], $result['table']['indexes']);
        $this->assertSame('InnoDB', $result['table']['engine']);
        $this->assertSame('utf8mb4', $result['table']['charset']);
        $this->assertSame([['id' => 1, 'server_url' => '', 'store_id' => '', 'api_key' => '', 'webhook_secret' => '']], $result['rows']);
        $this->assertSame('kept', $result['rowsAfterSecondCall'][0]['server_url']);
        $this->assertCount(1, $result['rowsAfterSecondCall']);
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
            if (isset($table['raw'])) {
                $table['raw'] = array_map(static fn (string $column): string => str_replace(['|(DC2Type:datetime)', 'year|int(4) unsigned|'], ['|', 'year|int(10) unsigned|'], $column), $table['raw']);
            }
            $schema[$name] = $table;
        }

        return $schema;
    }
}
