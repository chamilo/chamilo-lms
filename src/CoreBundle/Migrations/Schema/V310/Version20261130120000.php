<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Version20261130110000 copied the class subscriptions of the learning paths from c_lp_rel_usergroup to
 * resource_link, and nothing reads the table any more (its CLpRelUserGroup entity was removed). Drop it.
 *
 * Plain SQL only, guarded by hasTable(): a platform without the table (fresh install) does nothing.
 */
final class Version20261130120000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Drop c_lp_rel_usergroup, whose rows are now links of resource_link';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('c_lp_rel_usergroup')) {
            return;
        }

        $this->addSql('DROP TABLE c_lp_rel_usergroup');
    }

    public function down(Schema $schema): void
    {
        // The rows now live in resource_link: the table is not recreated.
    }
}
