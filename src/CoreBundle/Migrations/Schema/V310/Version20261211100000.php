<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

use const JSON_ERROR_NONE;

/**
 * Convert ticket_project_user_roles from the 1.11 format ("1:17,1", one project per line), written by
 * V200/Version20170627122900, to the JSON read by TicketProjectHelper ({"permissions":{"1":[17,1]}}).
 * Without it the helper cannot parse the value and only admins get the ticket icon in the topbar.
 * Values that are empty or already JSON are left alone, as is any line that cannot be parsed.
 */
final class Version20261211100000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Convert the legacy ticket_project_user_roles value to JSON.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('settings')) {
            return;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, selected_value FROM settings WHERE variable = 'ticket_project_user_roles'"
        );

        foreach ($rows as $row) {
            $value = trim((string) $row['selected_value']);
            if ('' === $value) {
                continue;
            }

            json_decode($value);
            if (JSON_ERROR_NONE === json_last_error()) {
                continue;
            }

            $json = self::convertLegacyValue($value);
            if (null === $json) {
                $this->write(\sprintf('Setting ticket_project_user_roles (id %d) is not in a known format, left untouched.', $row['id']));

                continue;
            }

            $this->addSql('UPDATE settings SET selected_value = ? WHERE id = ?', [$json, (int) $row['id']]);
        }
    }

    public function down(Schema $schema): void {}

    /**
     * @return string|null the JSON value, or null when a line is not "projectId:roleId,roleId"
     */
    public static function convertLegacyValue(string $value): ?string
    {
        $permissions = [];

        foreach (preg_split('/\R/', $value) as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }

            if (!preg_match('/^(\d+)\s*:\s*(\d+(?:\s*,\s*\d+)*)$/', $line, $matches)) {
                return null;
            }

            $permissions[(int) $matches[1]] = array_map('intval', preg_split('/\s*,\s*/', $matches[2]));
        }

        if ([] === $permissions) {
            return null;
        }

        return json_encode(['permissions' => $permissions]);
    }
}
