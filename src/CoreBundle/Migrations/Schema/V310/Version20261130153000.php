<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261130153000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Store enrollment-relative session announcement schedules and per-enrollment delivery claims.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('relative_scheduled_announcement')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE relative_scheduled_announcement (
                    id INT AUTO_INCREMENT NOT NULL,
                    announcement_id INT NOT NULL,
                    access_url_id INT DEFAULT NULL,
                    delay_days INT NOT NULL,
                    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                    UNIQUE INDEX uniq_relative_announcement (announcement_id),
                    INDEX idx_relative_announcement_portal (access_url_id),
                    PRIMARY KEY (id),
                    CONSTRAINT fk_relative_announcement_content FOREIGN KEY (announcement_id) REFERENCES scheduled_announcements (id) ON DELETE CASCADE,
                    CONSTRAINT fk_relative_announcement_portal FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB
                SQL);
        }
        if (!$schema->hasTable('relative_scheduled_announcement_delivery')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE relative_scheduled_announcement_delivery (
                    id INT AUTO_INCREMENT NOT NULL,
                    announcement_id INT NOT NULL,
                    subscription_id INT NOT NULL,
                    status VARCHAR(16) NOT NULL,
                    attempted_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                    UNIQUE INDEX uniq_relative_announcement_subscription (announcement_id, subscription_id),
                    INDEX idx_relative_delivery_subscription (subscription_id),
                    PRIMARY KEY (id),
                    CONSTRAINT fk_relative_delivery_announcement FOREIGN KEY (announcement_id) REFERENCES relative_scheduled_announcement (id) ON DELETE CASCADE,
                    CONSTRAINT fk_relative_delivery_subscription FOREIGN KEY (subscription_id) REFERENCES session_rel_user (id) ON DELETE CASCADE
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB
                SQL);
        }
    }

    public function down(Schema $schema): void
    {
        // Dropping the delivery claims could allow already attempted mail to be sent again.
        $this->throwIrreversibleMigrationException('Preserve relative announcement delivery history.');
    }
}
