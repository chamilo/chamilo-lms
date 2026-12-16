<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261201180000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add portal-scoped short URLs with optional expiration and last access date.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('short_url')) {
            $this->addSql(<<<'SQL'
CREATE TABLE short_url (
    id INT AUTO_INCREMENT NOT NULL,
    access_url_id INT NOT NULL,
    code VARCHAR(32) NOT NULL,
    original_link LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    accessed_at DATETIME DEFAULT NULL,
    UNIQUE INDEX uniq_short_url_code (code),
    INDEX idx_short_url_portal (access_url_id),
    PRIMARY KEY(id),
    CONSTRAINT fk_short_url_portal FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Existing short URLs must be preserved.');
    }
}
