<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261219160000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Copy AI previews to private resource snapshots while retaining both source columns.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$schema->hasTable('resource_history') || !$schema->hasTable('ai_document_recommendation'), 'Install both V310 prerequisites first (resource_history and ai_documentation_recommendation tables must exist).');
        $table = $schema->getTable('ai_document_recommendation');
        $this->abortIf($table->hasColumn('original_html') !== $table->hasColumn('proposed_html'), 'Incomplete legacy HTML schema.');
        $this->abortIf($table->hasColumn('original_history_id') !== $table->hasColumn('proposed_history_id'), 'Incomplete history schema.');
        if (!$table->hasColumn('original_html')) {
            $this->abortIf(!$table->hasColumn('original_history_id'), 'Missing AI history references.');

            return;
        }

        $invalid = $this->connection->fetchOne(<<<'SQL'
            SELECT COUNT(*)
            FROM ai_document_recommendation a
            LEFT JOIN c_document d ON d.iid = a.document_id
            LEFT JOIN resource_file f ON f.id = a.resource_file_id
            WHERE (a.original_html IS NULL) <> (a.proposed_html IS NULL)
               OR ((a.applied_at IS NOT NULL OR a.restored_at IS NOT NULL) AND a.original_html IS NULL)
               OR (a.original_html IS NOT NULL AND (
                   f.resource_node_id IS NULL OR d.resource_node_id IS NULL OR f.resource_node_id <> d.resource_node_id
                   OR SHA2(BINARY a.original_html, 256) <> a.original_sha256
               ))
            SQL);
        $this->abortIf((int) $invalid > 0, 'Inconsistent or orphaned AI previews. Check file ownership and original checksums before migrating.');

        if ($schema->getTable('resource_history')->getColumn('revision')->getNotnull()) {
            $this->addSql('ALTER TABLE resource_history MODIFY revision INT DEFAULT NULL');
        }
        if (!$table->hasColumn('original_history_id')) {
            $this->addSql(<<<'SQL'
                ALTER TABLE ai_document_recommendation
                    ADD original_history_id INT DEFAULT NULL,
                    ADD proposed_history_id INT DEFAULT NULL,
                    ADD INDEX idx_ai_original_history (original_history_id),
                    ADD INDEX idx_ai_proposed_history (proposed_history_id),
                    ADD CONSTRAINT fk_ai_original_history FOREIGN KEY (original_history_id) REFERENCES resource_history (id) ON DELETE SET NULL,
                    ADD CONSTRAINT fk_ai_proposed_history FOREIGN KEY (proposed_history_id) REFERENCES resource_history (id) ON DELETE SET NULL
                SQL);
        }

        // Only fixed column names are interpolated. Imports do not fabricate past Gedmo events.
        $scope = "SHA2(CONCAT_WS(':', 'ai-v1', a.id, a.course_id, COALESCE(a.session_id, 0), a.author_id, a.document_id, a.resource_file_id), 256)";
        foreach (['original' => 'NULL', 'proposed' => 'a.author_id'] as $side => $actor) {
            $match = "h.resource_file_id = a.resource_file_id AND h.node_id = d.resource_node_id
                AND h.revision IS NULL AND h.operation = 'ai_{$side}' AND h.scope_hash = {$scope}
                AND h.checksum = SHA2(BINARY a.{$side}_html, 256)";
            $this->addSql(<<<SQL
                INSERT INTO resource_history (resource_file_id, node_id, revision, actor_id, operation, scope_hash, checksum, payload, created_at)
                SELECT a.resource_file_id, d.resource_node_id, NULL, {$actor}, 'ai_{$side}', {$scope},
                       SHA2(BINARY a.{$side}_html, 256), REPLACE(TO_BASE64(BINARY a.{$side}_html), CHAR(10), ''), a.created_at
                FROM ai_document_recommendation a
                JOIN c_document d ON d.iid = a.document_id
                LEFT JOIN resource_history h ON {$match}
                WHERE a.{$side}_html IS NOT NULL AND a.{$side}_history_id IS NULL AND h.id IS NULL
                SQL);
            $this->addSql(<<<SQL
                UPDATE ai_document_recommendation a
                JOIN c_document d ON d.iid = a.document_id
                JOIN resource_history h ON {$match}
                SET a.{$side}_history_id = h.id
                WHERE a.{$side}_html IS NOT NULL AND a.{$side}_history_id IS NULL
                SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Keep the history references and original data.');
    }
}
