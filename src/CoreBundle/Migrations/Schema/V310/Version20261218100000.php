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

final class Version20261218100000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Refresh the AI providers JSON example: current models and endpoints, OpenAI Realtime narration, and the Claude, Mistral and DeepSeek blocks.';
    }

    public function up(Schema $schema): void
    {
        $example = null;
        foreach (SettingsValueTemplateFixtures::getTemplatesGrouped()['aihelpers'] ?? [] as $template) {
            if ('ai_providers' === ($template['variable'] ?? null)) {
                $example = $template['json_example'];

                break;
            }
        }

        if (!\is_array($example)) {
            throw new RuntimeException('The AI providers JSON template is missing.');
        }

        $json = json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // Only synchronize example metadata; never change the configured provider values.
        $this->addSql(
            'INSERT INTO settings_value_template (variable, json_example, created_at, updated_at)
             VALUES (?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE json_example = ?, updated_at = NOW()',
            ['ai_providers', $json, $json]
        );
        $this->addSql(
            'UPDATE settings s
             INNER JOIN settings_value_template t ON t.variable = s.variable
             SET s.value_template_id = t.id
             WHERE s.variable = ? AND s.category = ? AND s.subkey IS NULL',
            ['ai_providers', 'ai_helpers']
        );
    }

    public function down(Schema $schema): void
    {
        // Keep shared template metadata and existing administrator configuration intact.
    }
}
