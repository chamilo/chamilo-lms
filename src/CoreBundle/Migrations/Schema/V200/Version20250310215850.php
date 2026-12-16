<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Version20250310215900 saves the BBB and Zoom meetings through the ORM, whose mapping includes the scheduling
 * and join URL columns of conference_meeting: V310/Version20261007124500 only adds them for real. A migration from
 * 1.11 failed there on "Unknown column 'start_at'". Not in Version20250310215800, which platforms that are already
 * past it would not run again.
 */
final class Version20250310215850 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early the scheduling and join URL columns of conference meetings that the migration of the BBB and Zoom plugins needs';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('conference_meeting') && !$schema->getTable('conference_meeting')->hasColumn('start_at')) {
            $this->addSql(
                'ALTER TABLE conference_meeting
                    ADD start_at DATETIME DEFAULT NULL,
                    ADD end_at DATETIME DEFAULT NULL,
                    ADD join_url TEXT DEFAULT NULL'
            );
        }
    }

    public function down(Schema $schema): void {}
}
