<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The repair copies every legacy certificate into gradebook_certificate_legacy_reference as an upsert: a new
 * certificate is referenced with its import date, an already referenced one is refreshed without losing its
 * original import date. The "legacy" database is the test database itself, so nothing is missing (no file is
 * read); the upsert is what is observed.
 */
final class RepairLegacyCertificateHistoryCommandTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private string $root;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->root = sys_get_temp_dir().'/chamilo_legacy_root_'.getmypid();
        mkdir($this->root.'/app/upload/users', 0777, true);
    }

    protected function tearDown(): void
    {
        rmdir($this->root.'/app/upload/users');
        rmdir($this->root.'/app/upload');
        rmdir($this->root.'/app');
        rmdir($this->root);
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function runCommand(array $args): CommandTester
    {
        if (!$this->conn()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->markTestSkipped('The command reads the MySQL database of a 1.11 platform: upgrades are MySQL/MariaDB only.');
        }
        $tester = new CommandTester((new Application(self::$kernel))->find('chamilo:migration:repair-legacy-certificate-history'));
        $tester->execute($args + ['--source-database' => $this->conn()->fetchOne('SELECT DATABASE()'), '--legacy-root' => $this->root]);

        return $tester;
    }

    public function testApplyUpsertsTheReferencesAndKeepsTheImportDate(): void
    {
        $this->conn()->executeStatement('DELETE FROM gradebook_certificate_legacy_reference');
        $this->conn()->executeStatement("INSERT INTO gradebook_certificate (cat_id, user_id, score_certificate, created_at, path_certificate, publish) VALUES (NULL, 1, 50.5, '2019-03-04 05:06:07', '/a.html', 0)");
        $id = (int) $this->conn()->lastInsertId();

        $dry = $this->runCommand([]);
        $this->assertSame(Command::SUCCESS, $dry->getStatusCode(), $dry->getDisplay());
        $this->assertSame(0, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM gradebook_certificate_legacy_reference'), 'Read-only by default.');

        $apply = $this->runCommand(['--apply' => true, '--expected-count' => 0]);
        $this->assertSame(Command::SUCCESS, $apply->getStatusCode(), $apply->getDisplay());
        $row = $this->conn()->fetchAssociative('SELECT * FROM gradebook_certificate_legacy_reference WHERE certificate_id = ?', [$id]);
        $this->assertSame(1, (int) $row['legacy_user_id']);
        $this->assertSame(50.5, (float) $row['score_certificate']);
        $this->assertSame('2019-03-04 05:06:07', $row['created_at']);
        $this->assertSame('/a.html', $row['path_certificate']);
        $this->assertNotEmpty($row['imported_at']);

        $this->conn()->executeStatement("UPDATE gradebook_certificate_legacy_reference SET imported_at = '2020-01-01 00:00:00' WHERE certificate_id = ?", [$id]);
        $this->conn()->executeStatement("UPDATE gradebook_certificate SET score_certificate = 80, user_id = 2, path_certificate = '/b.html' WHERE id = ?", [$id]);
        $again = $this->runCommand(['--apply' => true, '--expected-count' => 0]);
        $this->assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        $row = $this->conn()->fetchAssociative('SELECT * FROM gradebook_certificate_legacy_reference WHERE certificate_id = ?', [$id]);
        $this->assertSame(2, (int) $row['legacy_user_id'], 'An existing reference is refreshed.');
        $this->assertSame(80.0, (float) $row['score_certificate']);
        $this->assertSame('/b.html', $row['path_certificate']);
        $this->assertSame('2020-01-01 00:00:00', $row['imported_at'], 'The first import date is kept.');
        $this->assertSame(1, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM gradebook_certificate_legacy_reference'));
    }
}
