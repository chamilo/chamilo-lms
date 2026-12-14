<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The settings queries of the web installer (public/main/install/install.lib.php): reading a setting back to
 * prefill the form of an update, locking the settings other portals may not change, and writing the values typed
 * in the form. The values come from the installation form, so a quote in the name of the institution must be
 * stored, not break (or inject into) the statement.
 *
 * The installer works with the entity manager it sets itself (Database::setManager) before the ORM is used, so
 * these functions only need the connection of that manager.
 */
final class InstallerSettingsQueriesTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        require_once api_get_path(SYS_CODE_PATH).'install/install.lib.php';
        $this->conn = self::getContainer()->get('doctrine')->getConnection();
    }

    private function setting(string $variable, string $column = 'selected_value'): mixed
    {
        return $this->conn->fetchOne("SELECT $column FROM settings WHERE variable = ?", [$variable]);
    }

    public function testASettingIsReadBackByItsExactVariableName(): void
    {
        $this->conn->update('settings', ['selected_value' => 'Read back'], ['variable' => 'institution']);

        $this->assertSame('Read back', get_config_param_from_db('institution'));
        $this->assertNull(get_config_param_from_db('no_such_setting_w6'));
        $this->assertNull(get_config_param_from_db("institution' OR '1'='1"), 'the name is bound, not interpolated');
    }

    public function testLockSettingsLocksTheListedSettingsOnly(): void
    {
        $this->conn->executeStatement('UPDATE settings SET access_url_locked = 0');

        lockSettings();

        $locked = $this->conn->fetchFirstColumn('SELECT DISTINCT variable FROM settings WHERE access_url_locked = 1');
        sort($locked);
        $expected = array_values(array_intersect(api_get_locked_settings(), $this->conn->fetchFirstColumn('SELECT DISTINCT variable FROM settings')));
        sort($expected);
        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $locked);
        $this->assertSame(0, (int) $this->setting('institution', 'access_url_locked'));
    }

    public function testInstallSettingsStoresTheValuesOfTheFormQuotesIncluded(): void
    {
        installSettings(
            "O'Brien \"Institute\"",
            'https://example.test/?a=1&b=2',
            'Site; DROP TABLE settings; --',
            'admin@example.test',
            'Last',
            'First',
            'english',
            true,
            false,
            '',
            'null://null',
            'from@example.test',
            "Chamilo 'mailer'",
            'Europe/Madrid'
        );

        $this->assertSame("O'Brien \"Institute\"", $this->setting('institution'));
        $this->assertSame('https://example.test/?a=1&b=2', $this->setting('institution_url'));
        $this->assertSame('Site; DROP TABLE settings; --', $this->setting('site_name'));
        $this->assertSame('admin@example.test', $this->setting('administrator_email'));
        $this->assertSame('Last', $this->setting('administrator_surname'));
        $this->assertSame('First', $this->setting('administrator_name'));
        $this->assertSame('english', $this->setting('platform_language'));
        $this->assertSame('1', $this->setting('allow_registration'), 'true is stored the way the old interpolation stored it');
        $this->assertSame('false', $this->setting('allow_registration_as_teacher'));
        $this->assertSame('Chamilo \'mailer\'', $this->setting('mailer_from_name'));
        $this->assertSame('Europe/Madrid', $this->setting('timezone'));
        $this->assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM settings WHERE variable = ?', ['institution']), 'one row per setting is written, never several');
    }
}
