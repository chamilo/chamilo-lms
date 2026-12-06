<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261201000100 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add assignment batch upload and maximum submission settings';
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
        if ($schema->hasTable('c_student_publication_assignment')) {
            $table = $schema->getTable('c_student_publication_assignment');
            if ($table->hasColumn('allow_multiple_files')) {
                $this->addSql('ALTER TABLE c_student_publication_assignment DROP allow_multiple_files');
            }
            if ($table->hasColumn('max_submissions')) {
                $this->addSql('ALTER TABLE c_student_publication_assignment DROP max_submissions');
            }
        }
    }
}
