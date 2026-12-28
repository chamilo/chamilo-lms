<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Drop the queue table of the removed AdvancedSubscription plugin. Version20261224120200 imports its
 * requests first.
 */
final class Version20261227210000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Drop the queue table of the removed AdvancedSubscription plugin.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('plugin_advanced_subscription_queue')) {
            $this->addSql('DROP TABLE plugin_advanced_subscription_queue');
        }
    }

    public function down(Schema $schema): void {}
}
