<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

final class Version20261209064000 extends AbstractMigrationChamilo
{
    private const string TABLE = 'resource_link';
    private const string INDEX = 'idx_rl_doc_list';
    private const array COLUMNS = ['c_id', 'session_id', 'group_id', 'parent_id'];

    public function getDescription(): string
    {
        return 'Add the contextual document list index on resource_link (refs #8147).';
    }

    public function isTransactional(): bool
    {
        // MySQL/MariaDB DDL commits independently.
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable(self::TABLE)) {
            throw new RuntimeException('The resource_link table is missing.');
        }

        $table = $schema->getTable(self::TABLE);
        foreach (self::COLUMNS as $column) {
            if (!$table->hasColumn($column)) {
                throw new RuntimeException('The resource_link column '.$column.' is missing.');
            }
        }

        if ($table->hasIndex(self::INDEX)) {
            $this->assertExpectedIndex($table->getIndex(self::INDEX));

            return;
        }

        // Existing installations may already have a manually applied optimization.
        // Do not create a redundant index or rename an administrator's index silently.
        foreach ($table->getIndexes() as $index) {
            if (self::COLUMNS === \array_slice($index->getColumns(), 0, \count(self::COLUMNS))) {
                throw new RuntimeException('An index already covers the document-list columns: '.$index->getName().'. Review it before applying this migration.');
            }
        }

        $this->addSql('CREATE INDEX idx_rl_doc_list ON resource_link (c_id, session_id, group_id, parent_id)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(self::TABLE) || !$schema->getTable(self::TABLE)->hasIndex(self::INDEX)) {
            return;
        }

        $this->assertExpectedIndex($schema->getTable(self::TABLE)->getIndex(self::INDEX));
        $this->addSql('DROP INDEX idx_rl_doc_list ON resource_link');
    }

    private function assertExpectedIndex(Index $index): void
    {
        if ($index->isUnique() || self::COLUMNS !== $index->getColumns()) {
            throw new RuntimeException('The existing document-list index has an unexpected definition.');
        }
    }
}
