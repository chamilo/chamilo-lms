<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/** Add before legacy ORM reads (notably V200/Version20201215160445); V310/Version20261202160000 adds it for existing installations. */
final class Version20170523105901 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early question and answer mode to course forums.';
    }

    public function up(Schema $schema): void
    {
        // Early migrations may already have added the column on upgraded installations.
        if ($schema->hasTable('c_forum_forum') && !$schema->getTable('c_forum_forum')->hasColumn('question_answer')) {
            $this->addSql('ALTER TABLE c_forum_forum ADD question_answer TINYINT(1) DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void {}
}
