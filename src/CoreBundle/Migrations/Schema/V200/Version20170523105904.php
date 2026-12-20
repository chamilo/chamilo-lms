<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Any migration that reads a setting through the ORM loads SettingsCurrent, whose mapping includes
 * value_template_id: Version20200101030000 only adds it for real, with its table, foreign key and index.
 * A migration from 1.11 failed on "t0.value_template_id" in Version20191206150030, where saving the assets of
 * the extra fields runs listeners that read settings. This one runs right after Version20, which renames
 * settings_current to settings, and adds only the column, with the same definition and guard.
 */
final class Version20170523105904 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early the value template column that the V200 ORM reads of settings need';
    }

    public function up(Schema $schema): void
    {
        // Both names, like Version20170523105900: Version20 normally renamed settings_current already.
        foreach (['settings', 'settings_current'] as $tableName) {
            if ($schema->hasTable($tableName) && !$schema->getTable($tableName)->hasColumn('value_template_id')) {
                $this->addSql('ALTER TABLE '.$tableName.' ADD value_template_id INT UNSIGNED DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void {}
}
