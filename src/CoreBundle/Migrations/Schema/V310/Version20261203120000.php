<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * A deleted course only reserves its id: release the code kept by the rows deleted before this change
 * (see CourseRepository::deleteCourse()). Version20261115121500 adds course.deleted_at.
 */
final class Version20261203120000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Release the code of deleted courses, which only keep their id reserved';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('course') || !$schema->getTable('course')->hasColumn('deleted_at')) {
            return;
        }

        $this->addSql(
            "UPDATE course SET code = CONCAT('_DELETED_', id), visual_code = NULL WHERE deleted_at IS NOT NULL AND code NOT LIKE '\\_DELETED\\_%'"
        );
    }

    public function down(Schema $schema): void
    {
        // The original codes are not kept: nothing to restore.
    }
}
