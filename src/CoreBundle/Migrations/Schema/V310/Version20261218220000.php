<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

final class Version20261218220000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Store actionable document analysis recommendations and approved AI revisions.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('ai_document_recommendation')) {
            return;
        }

        $newSchema = new Schema();
        $table = $newSchema->createTable('ai_document_recommendation');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        foreach (['document_id', 'course_id', 'author_id', 'resource_file_id'] as $column) {
            $table->addColumn($column, Types::INTEGER);
        }
        $table->addColumn('session_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('analysis_id', Types::STRING, ['length' => 32]);
        $table->addColumn('source', Types::STRING, ['length' => 32]);
        $table->addColumn('provider', Types::STRING, ['length' => 255]);
        $table->addColumn('original_sha256', Types::STRING, ['length' => 64]);
        $table->addColumn('recommendations', Types::JSON);
        $table->addColumn('selected_recommendations', Types::JSON);
        $table->addColumn('original_html', Types::TEXT, ['notnull' => false]);
        $table->addColumn('proposed_html', Types::TEXT, ['notnull' => false]);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('applied_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('restored_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('version', Types::INTEGER, ['default' => 1]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['course_id', 'session_id', 'author_id', 'id'], 'idx_ai_doc_rec_scope');
        $table->addForeignKeyConstraint('c_document', ['document_id'], ['iid'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('course', ['course_id'], ['id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('session', ['session_id'], ['id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('user', ['author_id'], ['id'], ['onDelete' => 'CASCADE']);

        foreach ($newSchema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        // Do not destroy the history of already applied document changes on rollback.
    }
}
