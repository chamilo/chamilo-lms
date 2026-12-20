<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\DataFixtures\SettingsCurrentFixtures;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Chamilo\CoreBundle\Service\Announcement\TrainingFollowUpPolicy;
use Doctrine\DBAL\Schema\Schema;
use RuntimeException;

final class Version20261202120000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Register opt-in training follow-ups and persist recipient-level delivery claims.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('settings')) {
            throw new RuntimeException('The settings table does not exist.');
        }
        $metadata = array_column(SettingsCurrentFixtures::getNewConfigurationSettings()['crons'], null, 'name');
        foreach (TrainingFollowUpPolicy::DEFAULTS as $variable => $default) {
            $entry = $metadata[$variable];
            $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM settings WHERE variable = ? AND access_url = 1 AND subkey IS NULL', [$variable]);
            if ($count > 1) {
                throw new RuntimeException('Duplicate training follow-up setting: '.$variable);
            }
            if (1 === $count) {
                $this->addSql('UPDATE settings SET category = ?, title = ?, comment = ?, access_url_changeable = 1 WHERE variable = ? AND access_url = 1 AND subkey IS NULL', ['crons', $entry['title'], $entry['comment'], $variable]);
            } else {
                $this->addSql('INSERT INTO settings (variable, category, title, comment, selected_value, access_url, access_url_changeable, access_url_locked) VALUES (?, ?, ?, ?, ?, 1, 1, 0)', [$variable, 'crons', $entry['title'], $entry['comment'], $default]);
            }
        }
        if (!$schema->hasTable('training_follow_up_delivery')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE training_follow_up_delivery (
                    id INT AUTO_INCREMENT NOT NULL,
                    access_url_id INT NOT NULL,
                    subscription_id INT NOT NULL,
                    status VARCHAR(16) NOT NULL,
                    attempted_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                    attempts INT DEFAULT 0 NOT NULL,
                    UNIQUE INDEX uniq_training_follow_up_subscription (access_url_id, subscription_id),
                    INDEX idx_training_follow_up_subscription (subscription_id),
                    PRIMARY KEY (id),
                    CONSTRAINT fk_training_follow_up_portal FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE CASCADE,
                    CONSTRAINT fk_training_follow_up_subscription FOREIGN KEY (subscription_id) REFERENCES session_rel_course_rel_user (id) ON DELETE CASCADE
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB
                SQL);
        }
    }

    public function down(Schema $schema): void
    {
        // Removing claims would allow already attempted mail to be sent again.
        $this->throwIrreversibleMigrationException('Preserve training follow-up delivery claims and administrator settings.');
    }
}
