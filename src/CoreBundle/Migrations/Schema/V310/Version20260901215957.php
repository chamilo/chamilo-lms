<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * V310\Version20261007130000 (Microsoft Teams tool) loads the courses through the ORM, and the Course entity maps
 * deleted_at (read by DeletedCourseFilter in every ORM query on courses) and language_id. A platform that already ran
 * V200 and has not reached V310\Version20261005120000 and V310\Version20261115121500 does not have those columns yet,
 * and V200\Version20201212195010, which adds them first on a migration from 1.11, never runs for it.
 * V310\Version20261005120000 adds language_id for real and V310\Version20261115121500 adds deleted_at for real.
 */
final class Version20260901215957 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early course.language_id and course.deleted_at for the migrations that load courses through the ORM';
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

        if ($courseTable->hasColumn('language_id') || !$courseTable->hasColumn('course_language')) {
            return;
        }

        // It stays nullable and course_language stays the source of truth until V310\Version20261005120000 refills
        // language_id, enforces it and drops course_language.
        $this->addSql('ALTER TABLE course ADD language_id INT DEFAULT NULL');
        $this->addSql(
            'UPDATE course c
             INNER JOIN language l ON l.isocode = c.course_language
             SET c.language_id = l.id'
        );
    }

    public function down(Schema $schema): void
    {
        // Nothing to undo: V310\Version20261005120000 and V310\Version20261115121500 own these columns.
    }
}
