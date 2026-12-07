<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * A deleted course keeps its row with deleted_at set, so that its id is never reused
 * (see DeletedCourseFilter and CourseRepository::deleteCourse()).
 */
final class Version20261115121500 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add course.deleted_at to keep the row of a deleted course';
    }

    public function up(Schema $schema): void
    {
        // Added first by V200\Version20201212195010 on a migration from 1.11, and by V210\Version20260417000000,
        // V300\Version20260724000000 or V310\Version20260901215957 on an upgrade that starts in that directory.
        if (!$schema->hasTable('course') || $schema->getTable('course')->hasColumn('deleted_at')) {
            return;
        }

        $this->addSql("ALTER TABLE course ADD deleted_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime)'");
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('course') || !$schema->getTable('course')->hasColumn('deleted_at')) {
            return;
        }

        // Deleted courses would become visible again: remove their rows first.
        $this->addSql('DELETE FROM course WHERE deleted_at IS NOT NULL');
        $this->addSql('ALTER TABLE course DROP deleted_at');
    }
}
