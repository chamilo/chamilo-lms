<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

final class Version20261219143000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Keep immutable resource file revisions with Gedmo audit metadata.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('resource_history')) {
            return;
        }

        $newSchema = new Schema();
        $table = $newSchema->createTable('resource_history');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        foreach (['resource_file_id', 'node_id', 'revision'] as $column) {
            $table->addColumn($column, Types::INTEGER);
        }
        $table->addColumn('actor_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('operation', Types::STRING, ['length' => 16]);
        $table->addColumn('scope_hash', Types::STRING, ['length' => 64]);
        $table->addColumn('checksum', Types::STRING, ['length' => 64]);
        $table->addColumn('payload', Types::TEXT);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['resource_file_id', 'revision'], 'uniq_resource_history_revision');
        $table->addForeignKeyConstraint('resource_file', ['resource_file_id'], ['id'], ['onDelete' => 'CASCADE']);

        foreach ($newSchema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing resource history would destroy saved revisions.');
    }
}
