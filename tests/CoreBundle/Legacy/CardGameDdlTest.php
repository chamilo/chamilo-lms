<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins the schema work of the CardGame plugin installer and uninstaller (table plugin_card_game), run in a child
 * process because DDL breaks the DAMA savepoint.
 */
final class CardGameDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    private const COLUMNS = [
        'id integer NOT NULL auto_increment',
        'user_id integer NOT NULL',
        'pan integer NOT NULL default=\'1\'',
        'access_date date NULL',
        'parts text length=65535 NOT NULL',
    ];

    private const INDEXES = [
        'INDEX idx_card_game_access_date (access_date)',
        'INDEX idx_card_game_user_id (user_id)',
        'PRIMARY PRIMARY (id)',
    ];

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    public function testInstallCreatesTheTable(): void
    {
        $table = self::runDdlScenario('card_game_install')['table'];

        $this->assertSame(self::COLUMNS, $table['columns']);
        $this->assertSame(self::INDEXES, $table['indexes']);
        $this->assertSame([], $table['foreignKeys']);
        $this->assertSame('InnoDB', $table['engine']);
        $this->assertSame('utf8mb4', $table['charset']);
    }

    public function testInstallingTwiceKeepsTheTableAndItsRows(): void
    {
        $result = self::runDdlScenario('card_game_install_twice');

        $this->assertSame([['user_id' => 5, 'pan' => 3, 'access_date' => '2030-01-02', 'parts' => '1,2']], $result['rows']);
        $this->assertSame(self::COLUMNS, $result['table']['columns']);
        $this->assertSame(self::INDEXES, $result['table']['indexes']);
    }

    public function testInstallBringsATableOfAnOlderInstallToTheCurrentColumnDefinitions(): void
    {
        $table = self::runDdlScenario('card_game_upgrade')['table'];

        $this->assertSame(self::COLUMNS, $table['columns']);
        $this->assertSame(self::INDEXES, $table['indexes']);
    }

    public function testUninstallDropsTheTableAndToleratesItsAbsence(): void
    {
        $result = self::runDdlScenario('card_game_uninstall');

        $this->assertTrue($result['before']);
        $this->assertFalse($result['after']);
        $this->assertFalse($result['afterTwice']);
    }
}
