<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Course documents deleted by a teacher stay restorable until this archive is purged.
 */
final class Version20261215140000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add the course document recycle bin.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('document_recycle_bin')) {
            return;
        }

        $table = $schema->createTable('document_recycle_bin');
        $table->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('document_id', 'integer', ['notnull' => true]);
        $table->addColumn('resource_node_id', 'integer', ['notnull' => true]);
        $table->addColumn('course_id', 'integer', ['notnull' => true]);
        $table->addColumn('session_id', 'integer', ['notnull' => false]);
        $table->addColumn('group_id', 'integer', ['notnull' => false]);
        $table->addColumn('parent_resource_node_id', 'integer', ['notnull' => false]);
        $table->addColumn('title', 'text', ['notnull' => true]);
        $table->addColumn('filetype', 'string', ['length' => 15, 'notnull' => true]);
        $table->addColumn('link_ids', 'json', ['notnull' => true]);
        $table->addColumn('node_ids', 'json', ['notnull' => true]);
        $table->addColumn('course_wide', 'boolean', ['notnull' => true, 'default' => false]);
        $table->addColumn('deleted_by', 'integer', ['notnull' => true]);
        $table->addColumn('deleted_at', 'datetime', ['notnull' => true]);
        $table->addColumn('restored_by', 'integer', ['notnull' => false]);
        $table->addColumn('restored_at', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['course_id', 'restored_at'], 'idx_doc_recycle_context');
        $table->addIndex(['resource_node_id', 'restored_at'], 'idx_doc_recycle_node');
        $table->addIndex(['deleted_at'], 'idx_doc_recycle_deleted');
    }

    public function down(Schema $schema): void
    {
        // Restoring a platform backup must not drop documents that teachers can still recover.
    }
}
