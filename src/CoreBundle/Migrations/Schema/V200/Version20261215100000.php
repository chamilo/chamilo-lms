<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261215100000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return "Move the showonline setting to the security category and rename it \"Display users' online status\" (values are kept).";
    }

    public function up(Schema $schema): void
    {
        $this->connection->executeStatement(
            "UPDATE settings
                SET category = 'security', title = ?, comment = ?
              WHERE variable = 'showonline'",
            [
                "Display users' online status",
                'Who can see the list of online users. With "No", users only see the online status of their friends and chat contacts.',
            ]
        );
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement(
            "UPDATE settings
                SET category = 'display', title = ?, comment = ?
              WHERE variable = 'showonline'",
            [
                "Who's Online",
                'Display the number of persons that are online?',
            ]
        );
    }
}
