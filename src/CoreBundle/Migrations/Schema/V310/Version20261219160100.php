<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261219160100 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Verify both AI snapshots byte for byte before removing the old HTML columns.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('ai_document_recommendation');
        $this->abortIf(!$table->hasColumn('original_history_id') || !$table->hasColumn('proposed_history_id'), 'Run Version20261219160000 first.');
        $this->abortIf($table->hasColumn('original_html') !== $table->hasColumn('proposed_html'), 'Incomplete legacy HTML schema.');
        if (!$table->hasColumn('original_html')) {
            return;
        }

        foreach (['original', 'proposed'] as $side) {
            $invalid = $this->connection->fetchOne(<<<SQL
                SELECT COUNT(*)
                FROM ai_document_recommendation a
                LEFT JOIN c_document d ON d.iid = a.document_id
                LEFT JOIN resource_file f ON f.id = a.resource_file_id
                LEFT JOIN resource_history h ON h.id = a.{$side}_history_id
                WHERE (a.original_html IS NULL) <> (a.proposed_html IS NULL)
                   OR (a.{$side}_html IS NOT NULL AND (
                       h.id IS NULL OR h.revision IS NOT NULL OR h.operation <> 'ai_{$side}'
                       OR f.resource_node_id IS NULL OR d.resource_node_id IS NULL
                       OR h.resource_file_id <> a.resource_file_id OR h.node_id <> d.resource_node_id
                       OR h.node_id <> f.resource_node_id
                       OR h.scope_hash <> SHA2(CONCAT_WS(':', 'ai-v1', a.id, a.course_id, COALESCE(a.session_id, 0), a.author_id, a.document_id, a.resource_file_id), 256)
                       OR h.checksum <> SHA2(BINARY a.{$side}_html, 256)
                       OR a.original_sha256 <> SHA2(BINARY a.original_html, 256)
                       OR NOT (FROM_BASE64(h.payload) <=> BINARY a.{$side}_html)
                   ))
                SQL);
            $this->abortIf((int) $invalid > 0, 'Snapshot verification failed for '.$side.'. Legacy HTML retained.');
        }

        $this->addSql('ALTER TABLE ai_document_recommendation DROP COLUMN original_html, DROP COLUMN proposed_html');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore from a verified backup before reverting to the previous application version.');
    }
}
