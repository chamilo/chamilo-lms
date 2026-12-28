<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * The invitations (3) and the requests (4) to a closed group were both stored as 3, and nothing tells them apart.
 */
final class Version20261227200000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Turn the pending invitations to the closed social groups into requests that a moderator accepts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE usergroup_rel_user SET relation_type = 4
            WHERE relation_type = 3
                AND usergroup_id IN (SELECT id FROM usergroup WHERE group_type = 1 AND visibility = '2')"
        );
    }

    public function down(Schema $schema): void {}
}
