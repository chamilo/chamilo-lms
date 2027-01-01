<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261231200000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add the lookup index of ai_requests to the platforms installed while Doctrine ORM 3 ignored its declaration.';
    }

    public function up(Schema $schema): void
    {
        // Version20250905071600 already added it on a migration from 1.11.
        if (!$schema->getTable('ai_requests')->hasIndex('idx_ai_requests_lookup')) {
            $this->addSql('CREATE INDEX idx_ai_requests_lookup ON ai_requests (tool_name, tool_item_id)');
        }
    }

    // The index can come from Version20250905071600, which removes it in its own down().
    public function down(Schema $schema): void {}
}
