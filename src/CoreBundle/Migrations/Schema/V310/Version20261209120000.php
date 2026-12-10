<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

/**
 * The YesNo form shows a blank enabled_imgmap as "Yes", so saving the editor settings turned it on.
 * Store the explicit default; an administrator's own value is kept.
 */
final class Version20261209120000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Set the blank editor.enabled_imgmap setting to its default "false".';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('settings')) {
            throw new RuntimeException('The settings table does not exist.');
        }

        $this->addSql(
            "UPDATE settings SET selected_value = 'false' WHERE variable = 'enabled_imgmap' AND (selected_value IS NULL OR selected_value = '')"
        );
    }

    public function down(Schema $schema): void
    {
        // Nothing to undo: a blank value and "false" both leave the button disabled.
    }
}
