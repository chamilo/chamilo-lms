<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;

final class Version20261222110000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Remove the automatic dates of the survey answers from the database: the application sets them.';
    }

    public function up(Schema $schema): void
    {
        // MODIFY and ON UPDATE CURRENT_TIMESTAMP only exist on MySQL/MariaDB.
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform || !$schema->hasTable('c_survey_answer')) {
            return;
        }

        $table = $schema->getTable('c_survey_answer');
        foreach (['created_at', 'updated_at'] as $columnName) {
            // The answers without dates keep them empty.
            if ($table->hasColumn($columnName) && null !== $table->getColumn($columnName)->getDefault()) {
                $this->addSql(\sprintf('ALTER TABLE c_survey_answer MODIFY %s DATETIME DEFAULT NULL', $columnName));
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Nothing to restore: the application sets the dates with or without the database defaults.
    }
}
