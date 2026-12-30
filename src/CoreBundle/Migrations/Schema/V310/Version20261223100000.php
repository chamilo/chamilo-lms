<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261223100000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Let the resource history keep versions of the texts of any course resource, not only of files.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('resource_history');
        if ($table->getColumn('resource_file_id')->getNotnull()) {
            $this->addSql('ALTER TABLE resource_history MODIFY resource_file_id INT DEFAULT NULL');
        }
        if (!$table->hasColumn('resource_node_id')) {
            $this->addSql('ALTER TABLE resource_history ADD resource_node_id INT DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_7A1A97A31BAD783F ON resource_history (resource_node_id)');
            $this->addSql('ALTER TABLE resource_history ADD CONSTRAINT FK_7A1A97A31BAD783F FOREIGN KEY (resource_node_id) REFERENCES resource_node (id) ON DELETE CASCADE');
        }
        if (!$table->hasIndex('idx_resource_history_node')) {
            $this->addSql('CREATE INDEX idx_resource_history_node ON resource_history (node_id)');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing the resource history columns would destroy saved versions.');
    }
}
