<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\DataFixtures\SettingsCurrentFixtures;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

/**
 * Register the temporary password settings on existing installations: disabled, with a lifetime of 1800 seconds.
 * Preserve any configured value and do not re-sync unrelated settings.
 */
final class Version20261210090000 extends AbstractMigrationChamilo
{
    private const string CATEGORY = 'registration';
    private const array DEFAULT_VALUES = [
        'user_temp_password' => 'false',
        'user_temp_password_limit' => '1800',
    ];

    public function getDescription(): string
    {
        return 'Register the temporary password settings, disabled by default.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('settings')) {
            throw new RuntimeException('The settings table does not exist.');
        }

        $metadataByName = [];
        foreach (SettingsCurrentFixtures::getNewConfigurationSettings()[self::CATEGORY] ?? [] as $candidate) {
            $metadataByName[$candidate['name'] ?? ''] = $candidate;
        }

        foreach (self::DEFAULT_VALUES as $variable => $defaultValue) {
            $metadata = $metadataByName[$variable] ?? null;
            if (null === $metadata) {
                throw new RuntimeException(\sprintf('Metadata of the setting %s is missing.', $variable));
            }

            $existing = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM settings WHERE variable = ? AND access_url = 1 AND subkey IS NULL',
                [$variable],
            );
            if ($existing > 1) {
                throw new RuntimeException(\sprintf('Duplicate global settings %s found.', $variable));
            }

            if (1 === $existing) {
                $this->addSql(
                    'UPDATE settings SET category = ?, title = ?, comment = ? WHERE variable = ? AND access_url = 1 AND subkey IS NULL',
                    [self::CATEGORY, (string) $metadata['title'], (string) $metadata['comment'], $variable],
                );

                continue;
            }

            $this->addSql(
                'INSERT INTO settings (variable, category, title, comment, selected_value, access_url, access_url_changeable, access_url_locked)'
                .' VALUES (?, ?, ?, ?, ?, 1, 0, 0)',
                [$variable, self::CATEGORY, (string) $metadata['title'], (string) $metadata['comment'], $defaultValue],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Keep the administrator's choice on rollback.
    }
}
