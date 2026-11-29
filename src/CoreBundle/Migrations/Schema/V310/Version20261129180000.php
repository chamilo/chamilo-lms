<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261129180000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Associate new system document templates with their access URL.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('system_template_portal')) {
            $this->addSql(<<<'SQL'
CREATE TABLE system_template_portal (
    id INT AUTO_INCREMENT NOT NULL,
    template_id INT NOT NULL,
    access_url_id INT DEFAULT NULL,
    UNIQUE INDEX UNIQ_SYSTEM_TEMPLATE_PORTAL_TEMPLATE (template_id),
    INDEX IDX_SYSTEM_TEMPLATE_PORTAL_URL (access_url_id),
    PRIMARY KEY(id),
    CONSTRAINT FK_SYSTEM_TEMPLATE_PORTAL_TEMPLATE FOREIGN KEY (template_id) REFERENCES system_template (id) ON DELETE CASCADE,
    CONSTRAINT FK_SYSTEM_TEMPLATE_PORTAL_URL FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }
    }

    public function down(Schema $schema): void
    {
        // Never drop ownership metadata: that would expose private templates as shared.
        $this->throwIrreversibleMigrationException('System template portal ownership must be preserved.');
    }
}
