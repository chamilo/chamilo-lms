<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use CustomCertificatePlugin;

/**
 * Pins the schema work of the CustomCertificate plugin that touches legacy tables: the uninstaller, update() (one-shot
 * import of the pre-2.0 gradebook_certificate_alternative table, which it then drops) and the visibility check on the
 * legacy c_item_property table. The legacy tables are created in a child process because DDL breaks the DAMA savepoint.
 */
final class CustomCertificateDdlTest extends PluginCharacterizationTestCase
{
    use PluginDdlScenarioTrait;

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'CustomCertificate/src/CustomCertificatePlugin.php';
    }

    public function testUninstallDropsThePluginTableAndToleratesItsAbsence(): void
    {
        $result = self::runDdlScenario('custom_certificate_uninstall');

        $this->assertTrue($result['before']);
        $this->assertFalse($result['after']);
        $this->assertFalse($result['afterTwice'], 'uninstalling again is a no-op');
    }

    public function testInstallingTwiceKeepsTheExistingTableInsteadOfCreatingItAgain(): void
    {
        $result = self::runDdlScenario('custom_certificate_install_twice');

        $this->assertNull($result['secondInstallError'], 'the install script skips the table it already created');
        $this->assertTrue($result['tableExists']);
    }

    public function testUpdateImportsTheLegacyAlternativeTableThenDropsIt(): void
    {
        $result = self::runDdlScenario('custom_certificate_update');

        $this->assertFalse($result['legacyTableLeft'], 'the legacy table is dropped once imported');
        $this->assertStringContainsString('Update', $result['output'], 'the update message is shown');
        $this->assertCount(3, $result['rows'], 'one row per legacy row, plus the default template of the one flagged default');
        [$course, $courseDefaultOwner, $default] = $result['rows'];

        $this->assertSame('5', (string) $course['c_id']);
        $this->assertSame('6', (string) $course['session_id']);
        $this->assertSame('course text', $course['content_course']);
        $this->assertSame('2', (string) $course['contents_type']);
        $this->assertSame('1', (string) $course['date_change']);
        $this->assertSame('3', (string) $course['type_date_expediction']);
        $this->assertSame('2030-01-02 00:00:00', $course['date_start']);
        $this->assertSame('Paris', $course['place']);
        $this->assertSame(['4', '5', '2031'], [(string) $course['day'], (string) $course['month'], (string) $course['year']]);
        $this->assertSame('sig', $course['signature_text1']);
        $this->assertSame('11', (string) $course['margin_left'], 'the legacy margin becomes the left margin');
        $this->assertSame('0', (string) $course['margin_right']);
        $this->assertSame('0', (string) $course['certificate_default']);

        $this->assertSame(['7', '0', 'default text', '22', '0'], [
            (string) $courseDefaultOwner['c_id'],
            (string) $courseDefaultOwner['session_id'],
            $courseDefaultOwner['content_course'],
            (string) $courseDefaultOwner['margin_left'],
            (string) $courseDefaultOwner['certificate_default'],
        ], 'the row flagged as default is also imported as a normal row of its course');
        $this->assertSame(['0', '0', 'default text', 'Lima', '1'], [
            (string) $default['c_id'],
            (string) $default['session_id'],
            $default['content_course'],
            $default['place'],
            (string) $default['certificate_default'],
        ], 'and as the platform default template (course 0, session 0)');
    }

    public function testUpdateDoesNothingWithoutTheLegacyTable(): void
    {
        $result = self::runDdlScenario('custom_certificate_update_without_legacy_table');

        $this->assertSame([], $result['rows']);
        $this->assertSame('', $result['output']);
        $this->assertFalse($result['legacyTableLeft']);
    }

    public function testLegacyItemPropertyCheckIsFalseWhileTheTableIsAbsent(): void
    {
        self::runDdlScenario('legacy_item_property_drop');

        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 1, 0));
    }

    public function testLegacyItemPropertyCheckFindsHiddenItemsOfTheToolAndSession(): void
    {
        self::runDdlScenario('legacy_item_property_create');
        $this->legacyRow('learnpath', 10, 0, 0);
        $this->legacyRow('learnpath', 11, 1, 0);
        $this->legacyRow('learnpath', 12, 0, 4);
        $this->legacyRow('learnpath', 13, 0, null);
        $this->legacyRow('learnpath_category', 14, 0, 0);

        $this->assertTrue(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 10, 0), 'hidden in the base session');
        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 11, 0), 'visible');
        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 12, 0), 'hidden, but in another session');
        $this->assertTrue(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 12, 4), 'hidden in that session');
        $this->assertTrue(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 13, 9), 'a row without session applies to every session');
        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 14, 0), 'another tool');
        $this->assertTrue(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath_category', 14, 0));
        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden('learnpath', 99, 0), 'unknown item');
    }

    public function testLegacyItemPropertyCheckBindsItsParameters(): void
    {
        self::runDdlScenario('legacy_item_property_create');
        $this->legacyRow('learnpath', 10, 0, 0);

        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden("learnpath' OR '1'='1", 10, 0), 'the tool is data, not SQL');
        $this->assertFalse(CustomCertificatePlugin::isLegacyItemPropertyHidden("x' OR ref = 10 -- ", 0, 0));
    }

    private function legacyRow(string $tool, int $ref, int $visibility, ?int $session): void
    {
        $this->conn->executeStatement(
            'INSERT INTO c_item_property (tool, ref, visibility, session_id) VALUES (?, ?, ?, ?)',
            [$tool, $ref, $visibility, $session]
        );
    }
}
