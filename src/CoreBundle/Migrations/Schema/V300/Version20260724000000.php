<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V300;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Same as V200\Version20201212195010, for the platforms that start their upgrade in V300 and so never run
 * the V200 one: the Course entity maps language_id and deleted_at, and DeletedCourseFilter reads deleted_at
 * in every ORM query on courses, so a V300 migration that loads a course through the ORM, directly or
 * through a shared service, fails without them. None names the Course entity today; this keeps V300 in
 * line with V210 and V310.
 *
 * V310\Version20261005120000 adds language_id for real and V310\Version20261115121500 adds deleted_at for
 * real; both skip what this one already added.
 */
final class Version20260724000000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early course.language_id and course.deleted_at for upgrades starting in V300';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('course')) {
            return;
        }

        $courseTable = $schema->getTable('course');

        if (!$courseTable->hasColumn('deleted_at')) {
            $this->addSql("ALTER TABLE course ADD deleted_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime)'");
        }

        // Nullable, and course_language stays the source of truth until V310\Version20261005120000 refills
        // language_id, enforces it and drops course_language.
        if ($courseTable->hasColumn('language_id') || !$courseTable->hasColumn('course_language')) {
            return;
        }

        $this->addSql('ALTER TABLE course ADD language_id INT DEFAULT NULL');
        $this->addSql(
            'UPDATE course c
             INNER JOIN language l ON l.isocode = c.course_language
             SET c.language_id = l.id'
        );
    }

    public function down(Schema $schema): void
    {
        // The real migrations own these columns.
    }
}
