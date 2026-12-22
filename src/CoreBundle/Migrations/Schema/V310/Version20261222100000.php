<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\DateTimeImmutableType;

final class Version20261222100000 extends AbstractMigrationChamilo
{
    /**
     * Columns mapped as datetime_immutable but created without the DC2Type comment.
     */
    private const array IMMUTABLE_COLUMNS = [
        'conference_bbb_analytics' => ['imported_at'],
        'open_badge3_issued_credential' => ['issued_at', 'revoked_at'],
        'open_badge3_issuer' => ['status_valid_until'],
        'open_badge3_operation' => ['requested_at', 'completed_at'],
        'open_badge3_signing_key' => ['registered_at'],
        'student_success_learner_analysis' => ['created_at', 'completed_at', 'deleted_at'],
        'student_success_learner_notice' => ['accepted_at'],
    ];

    /**
     * Indexes that an installation created from the entities got with the name Doctrine generates:
     * [table, generated name, name in the mapping, column, type].
     */
    private const array INDEXES = [
        ['ai_document_recommendation', 'IDX_7000627073B2F3C6', 'idx_ai_original_history', 'original_history_id', 'INDEX'],
        ['ai_document_recommendation', 'IDX_70006270AA82AB4C', 'idx_ai_proposed_history', 'proposed_history_id', 'INDEX'],
        ['conference_bbb_analytics', 'UNIQ_818CA88867433D9C', 'uniq_bbb_analytics_meeting', 'meeting_id', 'UNIQUE INDEX'],
    ];

    /**
     * Length that DBAL reports for a MySQL/MariaDB TEXT column. A LONGTEXT column has none.
     */
    private const int TEXT_LENGTH = 65535;

    public function getDescription(): string
    {
        return 'Align the date columns, the join URL and the index names of recent tables with the entity mapping.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::IMMUTABLE_COLUMNS as $tableName => $columnNames) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }

            $table = $schema->getTable($tableName);
            foreach ($columnNames as $columnName) {
                if (!$table->hasColumn($columnName)) {
                    continue;
                }

                $column = $table->getColumn($columnName);
                if ($column->getType() instanceof DateTimeImmutableType) {
                    continue;
                }

                $this->addSql(\sprintf(
                    "ALTER TABLE %s MODIFY %s DATETIME %s COMMENT '(DC2Type:datetime_immutable)'",
                    $tableName,
                    $columnName,
                    $column->getNotnull() ? 'NOT NULL' : 'DEFAULT NULL'
                ));
            }
        }

        if ($schema->hasTable('conference_meeting')) {
            $table = $schema->getTable('conference_meeting');
            if ($table->hasColumn('join_url') && self::TEXT_LENGTH === $table->getColumn('join_url')->getLength()) {
                $this->addSql('ALTER TABLE conference_meeting MODIFY join_url LONGTEXT DEFAULT NULL');
            }
        }

        // The other platforms have their own index names, see PortableSchemaListener.
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return;
        }

        foreach (self::INDEXES as [$tableName, $generatedName, $name, $columnName, $type]) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }

            $table = $schema->getTable($tableName);
            if (!$table->hasIndex($generatedName) || $table->hasIndex($name)) {
                continue;
            }

            // One statement, because the foreign key needs an index. MariaDB older than 10.5 has no RENAME INDEX.
            $this->addSql(\sprintf(
                'ALTER TABLE %s DROP INDEX %s, ADD %s %s (%s)',
                $tableName,
                $generatedName,
                $type,
                $name,
                $columnName
            ));
        }
    }

    public function down(Schema $schema): void
    {
        // The previous definitions were a mistake: there is nothing to restore.
    }
}
