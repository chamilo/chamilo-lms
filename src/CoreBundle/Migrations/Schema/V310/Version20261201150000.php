<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * The services of the UserRemoteService plugin now appear in the left sidebar menu, and each one can be
 * limited to some roles. The roles are stored as a JSON list of role codes; no list means every user.
 * The table only exists where the plugin is installed: UserRemoteServicePlugin::install() creates it
 * with the column on the other platforms.
 */
final class Version20261201150000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add the roles allowed to see each service of the UserRemoteService plugin';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('plugin_user_remote_service')
            && !$schema->getTable('plugin_user_remote_service')->hasColumn('roles')
        ) {
            $this->addSql('ALTER TABLE plugin_user_remote_service ADD roles LONGTEXT DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('plugin_user_remote_service')
            && $schema->getTable('plugin_user_remote_service')->hasColumn('roles')
        ) {
            $this->addSql('ALTER TABLE plugin_user_remote_service DROP roles');
        }
    }
}
