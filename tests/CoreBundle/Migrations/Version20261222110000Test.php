<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261222110000;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261222110000Test extends TestCase
{
    /**
     * The application sets the dates: a database value would also stamp the changes that are not an answer, on MySQL only.
     */
    public function testRemovesTheAutomaticDatesAndKeepsTheColumnsNullable(): void
    {
        self::assertSame(
            [
                'ALTER TABLE c_survey_answer MODIFY created_at DATETIME DEFAULT NULL',
                'ALTER TABLE c_survey_answer MODIFY updated_at DATETIME DEFAULT NULL',
            ],
            $this->statements('CURRENT_TIMESTAMP')
        );
    }

    public function testDoesNothingOnATableCreatedFromTheEntity(): void
    {
        self::assertSame([], $this->statements(null));
    }

    /**
     * @return list<string>
     */
    private function statements(?string $default): array
    {
        $schema = new Schema();
        $table = $schema->createTable('c_survey_answer');
        $table->addColumn('created_at', Types::DATETIME_MUTABLE, ['notnull' => false, 'default' => $default]);
        $table->addColumn('updated_at', Types::DATETIME_MUTABLE, ['notnull' => false, 'default' => $default]);

        // Never connects: the server version is enough to know the platform.
        $configuration = new Configuration();
        $configuration->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.0.32'], $configuration);

        $migration = new Version20261222110000($connection, new NullLogger());
        $migration->up($schema);

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }
}
