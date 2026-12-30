<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use DAMA\DoctrineTestBundle\PHPUnit\PHPUnitExtension;
use Doctrine\DBAL\Connection;
use PDO;
use PENSPlugin;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * PENSPlugin::savePackage(): stores the metadata of a received PENS package, one row per package_id. Written to pass on
 * the INSERT ... ON DUPLICATE KEY UPDATE implementation.
 */
final class PensSavePackageTest extends KernelTestCase
{
    private static bool $createdTable = false;
    private Connection $conn;

    public static function setUpBeforeClass(): void
    {
        PluginTestDatabase::skipUnlessMySql();
        parent::setUpBeforeClass();
        // The plugin installer creates the table; DDL cannot run inside the DAMA transaction, so it is done here, before it.
        $pdo = new PDO(
            \sprintf(
                'mysql:host=%s;port=%s;dbname=%s',
                $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
                $_SERVER['DATABASE_PORT'] ?? '3306',
                ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? '')
            ),
            $_SERVER['DATABASE_USER'] ?? 'root',
            $_SERVER['DATABASE_PASSWORD'] ?? ''
        );
        if (!$pdo->query("SHOW TABLES LIKE 'plugin_pens'")->fetch()) {
            $pdo->exec(
                'CREATE TABLE plugin_pens (
                    id INT UNSIGNED AUTO_INCREMENT NOT NULL,
                    pens_version VARCHAR(255) NOT NULL, package_type VARCHAR(255) NOT NULL,
                    package_type_version VARCHAR(255) NOT NULL, package_format VARCHAR(255) NOT NULL,
                    package_id VARCHAR(255) NOT NULL, client VARCHAR(255) NOT NULL, vendor_data TEXT DEFAULT NULL,
                    package_name VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL,
                    UNIQUE INDEX package_id (package_id), PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB'
            );
            self::$createdTable = true;
        }
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        if (self::$createdTable) {
            // DAMA 8 (PHPUnit 12) rolls the last test back only when the next one starts: release its metadata locks
            // first, or the DROP TABLE below waits for them forever.
            PHPUnitExtension::rollBack();
            // Leave the database as it was: the plugin installer tests expect the table to be created by the installer.
            $pdo = new PDO(
                \sprintf(
                    'mysql:host=%s;port=%s;dbname=%s',
                    $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
                    $_SERVER['DATABASE_PORT'] ?? '3306',
                    ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? '')
                ),
                $_SERVER['DATABASE_USER'] ?? 'root',
                $_SERVER['DATABASE_PASSWORD'] ?? ''
            );
            $pdo->exec('DROP TABLE IF EXISTS plugin_pens');
            self::$createdTable = false;
        }
    }

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $this->conn = self::getContainer()->get('doctrine')->getConnection();

        require_once api_get_path(SYS_PLUGIN_PATH).'Pens/lib/PENSPlugin.php';
    }

    private function package(string $id, array $over = []): array
    {
        return $over + [
            'pens_version' => '1.0.0', 'package_type' => 'aicc-pkg', 'package_type_version' => '3.5', 'package_format' => 'zip',
            'package_id' => $id, 'client' => 'lms', 'vendor_data' => 'v', 'package_name' => $id.'.zip',
        ];
    }

    private function rows(string $id): array
    {
        return $this->conn->fetchAllAssociative('SELECT * FROM plugin_pens WHERE package_id = ?', [$id]);
    }

    public function testANewPackageIsStoredWithItsCreationDateInUtc(): void
    {
        $before = time();

        PENSPlugin::savePackage($this->package('pk_new', ['client' => "o'brien \"q\"", 'vendor_data' => '']));

        $rows = $this->rows('pk_new');
        $this->assertCount(1, $rows);
        $this->assertSame(["o'brien \"q\"", '1.0.0', 'aicc-pkg', '3.5', 'zip', 'pk_new.zip', ''], [
            $rows[0]['client'], $rows[0]['pens_version'], $rows[0]['package_type'], $rows[0]['package_type_version'],
            $rows[0]['package_format'], $rows[0]['package_name'], $rows[0]['vendor_data'],
        ]);
        $this->assertNull($rows[0]['updated_at']);
        $this->assertGreaterThanOrEqual($before - 2, strtotime($rows[0]['created_at'].' UTC'));
        $this->assertLessThanOrEqual(time() + 2, strtotime($rows[0]['created_at'].' UTC'));
    }

    public function testASecondDeliveryOfThePackageIdUpdatesTheMetadataAndKeepsTheRowAndItsCreationDate(): void
    {
        PENSPlugin::savePackage($this->package('pk_dup'));
        $this->conn->executeStatement("UPDATE plugin_pens SET created_at = '2001-02-03 04:05:06' WHERE package_id = 'pk_dup'");
        $first = $this->rows('pk_dup')[0];

        PENSPlugin::savePackage($this->package('pk_dup', [
            'pens_version' => '2.0.0', 'package_type' => 'scorm', 'package_type_version' => '9', 'package_format' => 'pif',
            'client' => 'other', 'vendor_data' => 'v2', 'package_name' => 'renamed.zip',
        ]));

        $rows = $this->rows('pk_dup');
        $this->assertCount(1, $rows);
        $this->assertSame($first['id'], $rows[0]['id']);
        $this->assertSame('2001-02-03 04:05:06', $rows[0]['created_at'], 'the creation date is kept');
        $this->assertNotNull($rows[0]['updated_at']);
        $this->assertSame(['2.0.0', 'scorm', '9', 'pif', 'other', 'v2', 'renamed.zip'], [
            $rows[0]['pens_version'], $rows[0]['package_type'], $rows[0]['package_type_version'], $rows[0]['package_format'],
            $rows[0]['client'], $rows[0]['vendor_data'], $rows[0]['package_name'],
        ]);
    }

    public function testOtherPackagesAreNotTouched(): void
    {
        PENSPlugin::savePackage($this->package('pk_a'));
        PENSPlugin::savePackage($this->package('pk_b'));

        PENSPlugin::savePackage($this->package('pk_a', ['client' => 'changed']));

        $this->assertSame('lms', $this->rows('pk_b')[0]['client']);
        $this->assertNull($this->rows('pk_b')[0]['updated_at']);
    }
}
