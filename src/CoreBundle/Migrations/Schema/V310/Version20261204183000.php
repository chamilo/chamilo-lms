<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261204183000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Store imported BigBlueButton learning analytics separately from conference activity';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('conference_bbb_analytics')) {
            $this->addSql('CREATE TABLE conference_bbb_analytics (id INT AUTO_INCREMENT NOT NULL, meeting_id INT NOT NULL, report JSON NOT NULL, imported_at DATETIME NOT NULL, UNIQUE INDEX uniq_bbb_analytics_meeting (meeting_id), PRIMARY KEY(id), CONSTRAINT fk_bbb_analytics_meeting FOREIGN KEY (meeting_id) REFERENCES conference_meeting (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Imported learning analytics must be explicitly removed before dropping storage.');
    }
}
