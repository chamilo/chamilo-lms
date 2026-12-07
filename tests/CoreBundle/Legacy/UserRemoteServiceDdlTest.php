<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins the schema work of the UserRemoteService plugin installer and uninstaller (table plugin_user_remote_service),
 * run in a child process because DDL breaks the DAMA savepoint.
 */
final class UserRemoteServiceDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    public function testInstallCreatesTheTableAndInstallingAgainKeepsItsRows(): void
    {
        $result = self::runDdlScenario('user_remote_service_install');

        $this->assertSame([
            'id integer unsigned NOT NULL auto_increment',
            'title text NOT NULL',
            'url text NOT NULL',
            'roles text NULL',
            'icon string length=100 NULL',
        ], $result['table']['columns']);
        $this->assertSame([
            'id|int(10) unsigned|NO||auto_increment|',
            'title|longtext|NO|||',
            'url|longtext|NO|||',
            'roles|longtext|YES|NULL||',
            'icon|varchar(100)|YES|NULL||',
        ], $result['table']['raw']);
        $this->assertSame(['PRIMARY PRIMARY (id)'], $result['table']['indexes']);
        $this->assertSame([], $result['table']['foreignKeys']);
        $this->assertSame('InnoDB', $result['table']['engine']);
        $this->assertSame('utf8mb4', $result['table']['charset'], 'titles and URLs are free text');
        $this->assertSame(1, $result['rows']);
        $this->assertSame($result['table'], $result['tableAfterSecondInstall']);
    }

    public function testUninstallDropsTheTableAndToleratesItsAbsence(): void
    {
        $result = self::runDdlScenario('user_remote_service_uninstall');

        $this->assertTrue($result['before']);
        $this->assertFalse($result['after']);
        $this->assertFalse($result['afterTwice']);
    }
}
