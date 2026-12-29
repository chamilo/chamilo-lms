<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261229170000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add an index on track_e_downloads.down_date, to count the recent downloads without reading the whole table.';
    }

    public function up(Schema $schema): void
    {
        // An administrator may have added it already.
        if (!$schema->getTable('track_e_downloads')->hasIndex('idx_ted_down_date')) {
            $this->addSql('CREATE INDEX idx_ted_down_date ON track_e_downloads (down_date)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->getTable('track_e_downloads')->hasIndex('idx_ted_down_date')) {
            $this->addSql('DROP INDEX idx_ted_down_date ON track_e_downloads');
        }
    }
}
