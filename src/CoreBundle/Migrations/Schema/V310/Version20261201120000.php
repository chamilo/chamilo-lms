<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * The exercise player shows the type of each question next to its number ("Question 1 · Multiple choice"),
 * which the teacher could not hide, unlike the question title and number.
 */
final class Version20261201120000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add the exercise setting that hides the type of the questions in the exercise player';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('c_quiz') && !$schema->getTable('c_quiz')->hasColumn('hide_question_type')) {
            $this->addSql('ALTER TABLE c_quiz ADD hide_question_type TINYINT(1) DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('c_quiz') && $schema->getTable('c_quiz')->hasColumn('hide_question_type')) {
            $this->addSql('ALTER TABLE c_quiz DROP hide_question_type');
        }
    }
}
