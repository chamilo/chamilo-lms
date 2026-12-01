<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20201217124009 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early assignment submission settings before Version20201217124011 loads publications through the ORM';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('c_student_publication_assignment')) {
            return;
        }
        $table = $schema->getTable('c_student_publication_assignment');
        if (!$table->hasColumn('allow_multiple_files')) {
            $this->addSql('ALTER TABLE c_student_publication_assignment ADD allow_multiple_files TINYINT(1) NOT NULL DEFAULT 0');
        }
        if (!$table->hasColumn('max_submissions')) {
            $this->addSql('ALTER TABLE c_student_publication_assignment ADD max_submissions INT NOT NULL DEFAULT 0');
        }
    }

    public function down(Schema $schema): void
    {
        // The real V310 migration owns rollback.
    }
}
