<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261229110000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return "Move the showonline setting to the security category and rename it \"Display users' online status\" (the access stays the same).";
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

        // 1.11 allowed several levels, for example "world,users,course". The form has one choice, and it saves
        // "No" when it does not know the value: keep the widest level, which gives the same access.
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, selected_value FROM settings WHERE variable = 'showonline' AND selected_value LIKE '%,%'"
        );
        foreach ($rows as $row) {
            $levels = array_map('trim', explode(',', strtolower((string) $row['selected_value'])));
            $widest = array_values(array_intersect(['world', 'users', 'course'], $levels))[0] ?? 'no';
            $this->connection->update('settings', ['selected_value' => $widest], ['id' => $row['id']]);
        }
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
