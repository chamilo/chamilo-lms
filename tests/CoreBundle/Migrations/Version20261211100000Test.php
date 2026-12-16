<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Helpers\TicketProjectHelper;
use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261211100000;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;

final class Version20261211100000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $configuration = new Configuration();
        $configuration->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement(
            'CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, access_url INTEGER, variable TEXT, selected_value TEXT)'
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testConvertedValueGivesTeachersTheTicketIconRole(): void
    {
        $this->insert(1, "1:17,1\n2:4");

        $this->executeMigration();

        $value = $this->read(1);
        self::assertSame('{"permissions":{"1":[17,1],"2":[4]}}', $value);

        // The point of the migration: the helper must now resolve ROLE_TEACHER (id 1) for project 1.
        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn($value);
        $helper = new TicketProjectHelper(
            $this->createStub(Security::class),
            $settings,
            $this->createStub(EntityManagerInterface::class),
        );
        self::assertContains('ROLE_TEACHER', $helper->getAllowedRolesFromProject(1));
    }

    public function testLeavesEmptyJsonAndUnknownValuesUntouched(): void
    {
        $this->insert(1, '');
        $this->insert(2, '{"permissions":{"1":[1]}}');
        $this->insert(3, "['permissions' => [1 => [17]]");

        $this->executeMigration();

        self::assertSame('', $this->read(1));
        self::assertSame('{"permissions":{"1":[1]}}', $this->read(2));
        self::assertSame("['permissions' => [1 => [17]]", $this->read(3));
    }

    public function testConvertsEveryAccessUrlRowAndCanRunAgain(): void
    {
        $this->insert(1, '1:1');
        $this->insert(2, '1:17');

        $this->executeMigration();
        $this->executeMigration();

        self::assertSame('{"permissions":{"1":[1]}}', $this->read(1));
        self::assertSame('{"permissions":{"1":[17]}}', $this->read(2));
    }

    private function insert(int $accessUrl, string $value): void
    {
        $this->connection->executeStatement(
            "INSERT INTO settings (access_url, variable, selected_value) VALUES (?, 'ticket_project_user_roles', ?)",
            [$accessUrl, $value],
        );
    }

    private function read(int $accessUrl): string
    {
        return (string) $this->connection->fetchOne(
            "SELECT selected_value FROM settings WHERE variable = 'ticket_project_user_roles' AND access_url = ?",
            [$accessUrl],
        );
    }

    private function executeMigration(): void
    {
        $migration = new Version20261211100000($this->connection, new NullLogger());
        $migration->up($this->connection->createSchemaManager()->introspectSchema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters());
        }
    }
}
