<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * The two tables of the plugin, described with the DBAL schema API so that they are created on MySQL/MariaDB,
 * PostgreSQL and SQLite. On MySQL/MariaDB the DDL is what the former CREATE TABLE statements wrote: InnoDB, utf8mb4_unicode_ci,
 * and the identifiers received from the ECS (scopes, resource and person ids) as ascii_bin columns, compared byte by byte.
 * The other platforms compare text byte by byte by default, so they need no collation.
 */
final class CampusConnectSchema
{
    public static function createAssignmentTable(Connection $connection): void
    {
        if ($connection->createSchemaManager()->tablesExist([AssignmentStore::TABLE])) {
            return;
        }

        $table = new Table(AssignmentStore::TABLE);
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('access_url_id', Types::INTEGER);
        $table->addColumn('student_id', Types::INTEGER);
        $table->addColumn('assigned_by', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('ecs_scope', Types::STRING, self::asciiBinary($connection, 64, true));
        $table->addColumn('resource_id', Types::STRING, self::asciiBinary($connection, 20, false));
        $table->addColumn('owner_pid', Types::BIGINT);
        $table->addColumn('course_key_hash', Types::STRING, self::asciiBinary($connection, 64, true));
        $table->addColumn('course_name', Types::STRING, ['length' => 1024]);
        $table->addColumn('institution_name', Types::STRING, ['length' => 255]);
        $table->addColumn('assigned_at', Types::DATETIME_MUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['access_url_id', 'student_id', 'ecs_scope', 'resource_id'], 'uniq_cc_assignment');
        $table->addIndex(['student_id'], 'idx_cc_assignment_student');
        $table->addIndex(['assigned_by'], 'idx_cc_assignment_actor');
        $table->addForeignKeyConstraint('access_url', ['access_url_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cc_assignment_portal');
        $table->addForeignKeyConstraint('user', ['student_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cc_assignment_student');
        $table->addForeignKeyConstraint('user', ['assigned_by'], ['id'], ['onDelete' => 'SET NULL'], 'fk_cc_assignment_actor');
        // The unique key starts with access_url_id and serves its foreign key: no second index on that column (the schema API adds one).
        foreach ($table->getIndexes() as $index) {
            if (!$index->isPrimary() && !$index->isUnique() && ['access_url_id'] === $index->getColumns()) {
                $table->dropIndex($index->getName());
            }
        }
        self::addTableOptions($connection, $table);

        PluginSchemaHelper::createTable($connection, $table);
    }

    public static function createRemoteEnrolmentTable(Connection $connection): void
    {
        if ($connection->createSchemaManager()->tablesExist([RemoteEnrolment::TABLE])) {
            return;
        }

        $table = new Table(RemoteEnrolment::TABLE);
        $table->addColumn('assignment_id', Types::INTEGER);
        $table->addColumn('access_url_id', Types::INTEGER);
        $table->addColumn('student_id', Types::INTEGER);
        $table->addColumn('ecs_scope', Types::STRING, self::asciiBinary($connection, 64, true));
        $table->addColumn('owner_pid', Types::BIGINT);
        $table->addColumn('catalogue_id', Types::STRING, self::asciiBinary($connection, 20, false));
        $table->addColumn('cms_id', Types::STRING, self::asciiBinary($connection, 20, false));
        $table->addColumn('lecture_id', Types::STRING, ['length' => 255]);
        $table->addColumn('sender_mid', Types::BIGINT);
        $table->addColumn('receiver_mid', Types::BIGINT);
        $table->addColumn('community_id', Types::BIGINT);
        $table->addColumn('person_id', Types::STRING, self::asciiBinary($connection, 64, false));
        $table->addColumn('membership_id', Types::STRING, self::asciiBinary($connection, 20, false) + ['notnull' => false]);
        $table->addColumn('state', Types::STRING, self::asciiBinary($connection, 24, false));
        $table->addColumn('updated_at', Types::DATETIME_MUTABLE);
        $table->setPrimaryKey(['assignment_id']);
        $table->addUniqueIndex(['person_id'], 'uniq_cc_remote_person');
        $table->addIndex(['access_url_id', 'state'], 'idx_cc_remote_portal_state');
        self::addTableOptions($connection, $table);

        PluginSchemaHelper::createTable($connection, $table);
    }

    /**
     * @return array<string, mixed>
     */
    private static function asciiBinary(Connection $connection, int $length, bool $fixed): array
    {
        $options = ['length' => $length, 'fixed' => $fixed];
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $options['platformOptions'] = ['charset' => 'ascii', 'collation' => 'ascii_bin'];
        }

        return $options;
    }

    private static function addTableOptions(Connection $connection, Table $table): void
    {
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $table->addOption('engine', 'InnoDB');
            $table->addOption('charset', 'utf8mb4');
            $table->addOption('collate', 'utf8mb4_unicode_ci');
        }
    }
}
