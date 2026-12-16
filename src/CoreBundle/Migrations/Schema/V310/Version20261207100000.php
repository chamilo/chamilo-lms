<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Each service of the UserRemoteService plugin can have its own icon in the left sidebar menu, an MDI
 * class; no icon means the default one (mdi-web), as before. The table only exists where the plugin is
 * installed: UserRemoteServicePlugin::install() creates it with the column on the other platforms.
 */
final class Version20261207100000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add the sidebar menu icon of each service of the UserRemoteService plugin';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('plugin_user_remote_service')
            && !$schema->getTable('plugin_user_remote_service')->hasColumn('icon')
        ) {
            $this->addSql('ALTER TABLE plugin_user_remote_service ADD icon VARCHAR(100) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('plugin_user_remote_service')
            && $schema->getTable('plugin_user_remote_service')->hasColumn('icon')
        ) {
            $this->addSql('ALTER TABLE plugin_user_remote_service DROP icon');
        }
    }
}
