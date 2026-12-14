<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins the schema work of the Positioning plugin (table plugin_positioning_exercise): creation, no-op on an existing
 * table, uninstall. Run in a child process because DDL breaks the DAMA savepoint. The plugin's install() also installs
 * course settings in every course, so the scenarios call the table creation on its own.
 */
final class PositioningDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    private const COLUMNS = [
        'id integer unsigned NOT NULL auto_increment',
        'exercise_id integer unsigned NOT NULL',
        'c_id integer unsigned NOT NULL',
        'session_id integer unsigned NULL',
        'is_initial boolean NOT NULL',
        'is_final boolean NOT NULL',
    ];

    private const RAW_COLUMNS = [
        'id|int(10) unsigned|NO||auto_increment|',
        'exercise_id|int(10) unsigned|NO|||',
        'c_id|int(10) unsigned|NO|||',
        'session_id|int(10) unsigned|YES|NULL||',
        'is_initial|tinyint(1)|NO|||',
        'is_final|tinyint(1)|NO|||',
    ];

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    public function testTheTableIsCreatedWithTheSameDefinitionAsTheOneOfTheOriginalInstaller(): void
    {
        $original = self::runDdlScenario('positioning_old_ddl')['table'];
        $result = self::runDdlScenario('positioning_create');

        $this->assertSame(self::COLUMNS, $original['columns']);
        $this->assertSame(self::COLUMNS, $result['table']['columns']);
        $this->assertSame(self::RAW_COLUMNS, $result['table']['raw']);
        $this->assertSame(['PRIMARY PRIMARY (id)'], $result['table']['indexes']);
        $this->assertSame([], $result['table']['foreignKeys']);
        $this->assertSame('InnoDB', $result['table']['engine']);
        $this->assertSame('utf8mb4', $result['table']['charset']);
        $this->assertSame([['exercise_id' => 1, 'c_id' => 2, 'session_id' => null, 'is_initial' => 1, 'is_final' => 0]], $result['rows'], 'creating again keeps the rows');
    }

    public function testCreatingOverATableOfTheOriginalInstallerChangesNothing(): void
    {
        $result = self::runDdlScenario('positioning_create_over_old_ddl');

        $this->assertTrue($result['unchanged']);
        $this->assertSame(1, $result['rows']);
    }

    public function testUninstallDropsTheTableAndToleratesItsAbsence(): void
    {
        $result = self::runDdlScenario('positioning_uninstall');

        $this->assertTrue($result['before']);
        $this->assertFalse($result['after']);
        $this->assertFalse($result['afterTwice']);
    }
}
