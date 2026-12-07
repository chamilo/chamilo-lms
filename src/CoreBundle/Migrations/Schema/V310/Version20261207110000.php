<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\DataFixtures\SettingsValueTemplateFixtures;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class Version20261207110000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Synchronize the main menu entries per role JSON example so it lists every supported role key.';
    }

    public function up(Schema $schema): void
    {
        $example = null;
        foreach (SettingsValueTemplateFixtures::getTemplatesGrouped()['display'] ?? [] as $template) {
            if ('show_tabs_per_role' === ($template['variable'] ?? null)) {
                $example = $template['json_example'];

                break;
            }
        }

        if (!\is_array($example)) {
            throw new RuntimeException('The main menu entries per role JSON template is missing.');
        }

        $json = json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // Only the example shown to the administrator: the configured value is kept.
        $this->addSql(
            'INSERT INTO settings_value_template (variable, json_example, created_at, updated_at)
             VALUES (?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE json_example = ?, updated_at = NOW()',
            ['show_tabs_per_role', $json, $json]
        );
        $this->addSql(
            'UPDATE settings s
             INNER JOIN settings_value_template t ON t.variable = s.variable
             SET s.value_template_id = t.id
             WHERE s.variable = ? AND s.category = ? AND s.subkey IS NULL',
            ['show_tabs_per_role', 'display']
        );
    }

    public function down(Schema $schema): void
    {
        // Keep shared template metadata and existing administrator configuration intact.
    }
}
