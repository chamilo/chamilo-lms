<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins the schema work of the StudentFollowUp plugin installer and uninstaller (table sfu_post, with foreign keys to
 * user and to itself), run in a child process because DDL breaks the DAMA savepoint.
 *
 * The table goes when the class ends: its foreign keys to user make the "every foreign key to user is covered" audits
 * (UserMergeHelperHardeningTest, UserRepositoryHardDeleteTest) fail while it exists.
 */
final class StudentFollowUpDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    private const RAW_COLUMNS = [
        'id|int(11)|NO||auto_increment|',
        'insert_user_id|int(11)|NO|||',
        'user_id|int(11)|NO|||',
        'parent_id|int(11)|YES|NULL||',
        'title|longtext|NO|||',
        'content|longtext|YES|NULL||',
        'external_care_id|varchar(255)|YES|NULL||',
        'created_at|datetime|YES|NULL||(DC2Type:datetime)',
        'updated_at|datetime|YES|NULL||(DC2Type:datetime)',
        'private|tinyint(1)|NO|||',
        'external_source|tinyint(1)|NO|||',
        'tags|longtext|NO|||(DC2Type:array)',
        'attachment|varchar(255)|NO|||',
        'lft|int(11)|YES|NULL||',
        'rgt|int(11)|YES|NULL||',
        'lvl|int(11)|YES|NULL||',
        'root|int(11)|YES|NULL||',
    ];

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    public function testInstallCreatesTheTableWithItsColumnsIndexesAndForeignKeys(): void
    {
        $table = self::runDdlScenario('sfu_install')['table'];

        $this->assertSame([
            'id integer NOT NULL auto_increment',
            'insert_user_id integer NOT NULL',
            'user_id integer NOT NULL',
            'parent_id integer NULL',
            'title text NOT NULL',
            'content text NULL',
            'external_care_id string length=255 NULL',
            'created_at datetime NULL',
            'updated_at datetime NULL',
            'private boolean NOT NULL',
            'external_source boolean NOT NULL',
            'tags array NOT NULL',
            'attachment string length=255 NOT NULL',
            'lft integer NULL',
            'rgt integer NULL',
            'lvl integer NULL',
            'root integer NULL',
        ], $table['columns']);
        $this->assertSame(self::RAW_COLUMNS, $table['raw'], 'what the server stores, including the Doctrine type hints (array for tags; datetime, as on every column the ORM schema creates)');
        $this->assertSame([
            'INDEX IDX_35F9473C727ACA70 (parent_id)',
            'INDEX IDX_35F9473C9C859CC3 (insert_user_id)',
            'INDEX IDX_35F9473CA76ED395 (user_id)',
            'PRIMARY PRIMARY (id)',
        ], $table['indexes']);
        $this->assertSame([
            "FK_35F9473C727ACA70 (parent_id) -> sfu_post (id) onDelete='SET NULL'",
            'FK_35F9473C9C859CC3 (insert_user_id) -> user (id) onDelete=NULL',
            'FK_35F9473CA76ED395 (user_id) -> user (id) onDelete=NULL',
        ], $table['foreignKeys']);
        $this->assertSame('InnoDB', $table['engine']);
        $this->assertStringStartsWith('utf8', $table['charset']);
        $this->assertNotSame('utf8mb4', $table['charset'], 'the table has always been utf8, not utf8mb4');
        $this->assertSame('utf8_unicode_ci', str_replace('utf8mb3', 'utf8', $table['collation']));
    }

    public function testInstallingAgainLeavesTheExistingTableAlone(): void
    {
        $result = self::runDdlScenario('sfu_install');

        $this->assertSame($result['table'], $result['tableAfterSecondInstall']);
    }

    public function testUninstallDropsTheTableAndToleratesItsAbsence(): void
    {
        $result = self::runDdlScenario('sfu_uninstall');

        $this->assertTrue($result['before']);
        $this->assertFalse($result['after']);
        $this->assertFalse($result['afterTwice']);
    }
}
