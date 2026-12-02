<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Version20261130100000 copied the class subscriptions of the learning path categories from
 * c_lp_category_rel_usergroup to resource_link, and nothing reads the table any more (it only ever existed on a
 * platform where it was created by hand for the 1.11.x allow_lp_subscription_to_usergroups feature). Drop it.
 *
 * Plain SQL only, guarded by hasTable(): a platform without the table does nothing.
 */
final class Version20261130130000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Drop c_lp_category_rel_usergroup, whose rows are now links of resource_link';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('c_lp_category_rel_usergroup')) {
            return;
        }

        $this->addSql('DROP TABLE c_lp_category_rel_usergroup');
    }

    public function down(Schema $schema): void
    {
        // The rows now live in resource_link: the table is not recreated.
    }
}
