<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\DataFixtures\SettingsCurrentFixtures;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

/**
 * Session subscription requests: the session columns, the request table, the settings (disabled), and
 * the queue of the removed AdvancedSubscription plugin, imported then dropped.
 */
final class Version20261228090000 extends AbstractMigrationChamilo
{
    private const array COLUMNS = [
        'subscription_request_mode' => 'SMALLINT DEFAULT 0 NOT NULL',
        'seats' => 'INT DEFAULT NULL',
        'teaching_hours' => 'INT DEFAULT NULL',
        'cost' => 'NUMERIC(10, 2) DEFAULT NULL',
        'subscription_terms' => 'LONGTEXT DEFAULT NULL',
        'induction_session_id' => 'INT DEFAULT NULL',
    ];

    private const string CATEGORY = 'workflows';

    /**
     * Variable => default value.
     */
    private const array VARIABLES = [
        'session_subscription_requests_enabled' => 'false',
        'session_subscription_request_without_boss' => 'skip',
        'session_subscription_request_max_sessions' => '0',
        'session_subscription_request_max_hours' => '0',
        'session_subscription_request_max_cost' => '0',
        'session_subscription_request_year_start' => '01-01',
        'session_subscription_request_require_induction' => 'false',
        'session_subscription_request_link_days' => '14',
        'session_subscription_request_terms' => '',
    ];

    public function getDescription(): string
    {
        return 'Add the session subscription requests and replace the AdvancedSubscription plugin queue.';
    }

    public function up(Schema $schema): void
    {
        $this->addSchema($schema);
        $this->addSettings($schema);
        $this->importPluginQueue($schema);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing the subscription requests would destroy the recorded decisions.');
    }

    private function addSchema(Schema $schema): void
    {
        // V200\Version20201212114906 (from 1.11) or V310\Version20261124095000 adds the columns first.
        $session = $schema->getTable('session');
        foreach (self::COLUMNS as $column => $definition) {
            if (!$session->hasColumn($column)) {
                $this->addSql('ALTER TABLE session ADD '.$column.' '.$definition);
            }
        }

        if (!$session->hasIndex('IDX_D044D5D464D4DC82')) {
            $this->addSql('CREATE INDEX IDX_D044D5D464D4DC82 ON session (induction_session_id)');
            $this->addSql('ALTER TABLE session ADD CONSTRAINT FK_D044D5D464D4DC82 FOREIGN KEY (induction_session_id) REFERENCES session (id) ON DELETE SET NULL');
        }

        if (!$schema->hasTable('session_subscription_request')) {
            $this->addSql('CREATE TABLE session_subscription_request (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, session_id INT NOT NULL, access_url_id INT NOT NULL, boss_decided_by_id INT DEFAULT NULL, admin_decided_by_id INT DEFAULT NULL, status SMALLINT NOT NULL, requested_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', boss_decided_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime)\', admin_decided_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime)\', reason LONGTEXT DEFAULT NULL, terms_accepted_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime)\', terms_snapshot LONGTEXT DEFAULT NULL, link_expires_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime)\', INDEX idx_ssr_session_status (session_id, status), INDEX idx_ssr_user_status (user_id, status), INDEX IDX_616C9707A76ED395 (user_id), INDEX IDX_616C9707613FECDF (session_id), INDEX IDX_616C970773444FD5 (access_url_id), INDEX IDX_616C97074D6CCFF9 (boss_decided_by_id), INDEX IDX_616C97073CA9960C (admin_decided_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC');
            $this->addSql('ALTER TABLE session_subscription_request ADD CONSTRAINT FK_616C9707A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE session_subscription_request ADD CONSTRAINT FK_616C9707613FECDF FOREIGN KEY (session_id) REFERENCES session (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE session_subscription_request ADD CONSTRAINT FK_616C970773444FD5 FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE session_subscription_request ADD CONSTRAINT FK_616C97074D6CCFF9 FOREIGN KEY (boss_decided_by_id) REFERENCES user (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE session_subscription_request ADD CONSTRAINT FK_616C97073CA9960C FOREIGN KEY (admin_decided_by_id) REFERENCES user (id) ON DELETE SET NULL');
        }
    }

    private function addSettings(Schema $schema): void
    {
        if (!$schema->hasTable('settings')) {
            throw new RuntimeException('The settings table does not exist.');
        }

        $metadataByName = [];
        foreach (SettingsCurrentFixtures::getNewConfigurationSettings()[self::CATEGORY] ?? [] as $candidate) {
            $metadataByName[$candidate['name'] ?? ''] = $candidate;
        }

        foreach (self::VARIABLES as $variable => $default) {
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
                [$variable, self::CATEGORY, (string) $metadata['title'], (string) $metadata['comment'], $default],
            );
        }
    }

    private function importPluginQueue(Schema $schema): void
    {
        if (!$schema->hasTable('plugin_advanced_subscription_queue')) {
            return;
        }

        // Old statuses: 0 started, 1 rejected by the boss, 2 approved by the boss, 3 rejected by the
        // administrator, 10 approved. A request belongs to the access URL of its session.
        $this->addSql(
            'INSERT INTO session_subscription_request (user_id, session_id, access_url_id, status, requested_at)
             SELECT q.user_id, q.session_id, MIN(au.access_url_id),
                    CASE q.status WHEN 0 THEN 1 WHEN 1 THEN 3 WHEN 2 THEN 2 WHEN 3 THEN 4 ELSE 5 END,
                    q.created_at
             FROM plugin_advanced_subscription_queue q
             INNER JOIN user u ON u.id = q.user_id
             INNER JOIN session s ON s.id = q.session_id
             INNER JOIN access_url_rel_session au ON au.session_id = s.id
             WHERE q.status IN (0, 1, 2, 3, 10)
               AND NOT EXISTS (
                   SELECT 1 FROM session_subscription_request r
                   WHERE r.user_id = q.user_id AND r.session_id = q.session_id
               )
             GROUP BY q.id, q.user_id, q.session_id, q.status, q.created_at'
        );

        // Only after the import: the queued statements run in this order.
        $this->addSql('DROP TABLE plugin_advanced_subscription_queue');
    }
}
