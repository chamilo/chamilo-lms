<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261222100000;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261222100000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Never connects: the server version is enough to know the platform.
        $configuration = new Configuration();
        $configuration->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.0.32'], $configuration);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testKeepsTheNullabilityOfTheDatesItAligns(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('open_badge3_operation');
        $table->addColumn('requested_at', Types::DATETIME_MUTABLE);
        $table->addColumn('completed_at', Types::DATETIME_MUTABLE, ['notnull' => false]);

        // A pending operation has no completion date: the column must go on accepting NULL.
        self::assertSame(
            [
                "ALTER TABLE open_badge3_operation MODIFY requested_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)'",
                "ALTER TABLE open_badge3_operation MODIFY completed_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'",
            ],
            $this->statements($schema)
        );
    }

    public function testWidensTheJoinUrlOnlyWhenItIsAText(): void
    {
        $schema = new Schema();
        $schema->createTable('conference_meeting')->addColumn('join_url', Types::TEXT, ['notnull' => false, 'length' => 65535]);

        self::assertSame(
            ['ALTER TABLE conference_meeting MODIFY join_url LONGTEXT DEFAULT NULL'],
            $this->statements($schema)
        );
    }

    public function testGivesTheGeneratedIndexTheNameOfTheMappingAndKeepsItUnique(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('conference_bbb_analytics');
        $table->addColumn('meeting_id', Types::INTEGER);
        $table->addUniqueIndex(['meeting_id'], 'UNIQ_818CA88867433D9C');

        // The foreign key on meeting_id needs an index at any time, and a meeting has only one report.
        self::assertSame(
            ['ALTER TABLE conference_bbb_analytics DROP INDEX UNIQ_818CA88867433D9C, ADD UNIQUE INDEX uniq_bbb_analytics_meeting (meeting_id)'],
            $this->statements($schema)
        );
    }

    public function testDoesNothingOnASchemaCreatedFromTheEntities(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('conference_bbb_analytics');
        $table->addColumn('imported_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('meeting_id', Types::INTEGER);
        $table->addUniqueIndex(['meeting_id'], 'uniq_bbb_analytics_meeting');
        $schema->createTable('conference_meeting')->addColumn('join_url', Types::TEXT, ['notnull' => false]);

        self::assertSame([], $this->statements($schema));
    }

    /**
     * @return list<string>
     */
    private function statements(Schema $schema): array
    {
        $migration = new Version20261222100000($this->connection, new NullLogger());
        $migration->up($schema);

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }
}
