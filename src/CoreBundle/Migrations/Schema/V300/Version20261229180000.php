<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V300;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Common files: the public files of each access URL, managed from the administration.
 */
final class Version20261229180000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add the common_file table of the public common files of each access URL.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('common_file')) {
            return;
        }

        $this->addSql(
            'CREATE TABLE common_file (id INT AUTO_INCREMENT NOT NULL, access_url_id INT NOT NULL, created_by INT DEFAULT NULL, title VARCHAR(255) NOT NULL, file_name VARCHAR(190) NOT NULL, mime_type VARCHAR(255) NOT NULL, size INT NOT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', UNIQUE INDEX UNIQ_COMMON_FILE_URL_NAME (access_url_id, file_name), INDEX IDX_3C072E8173444FD5 (access_url_id), INDEX IDX_3C072E81DE12AB56 (created_by), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC'
        );
        $this->addSql(
            'ALTER TABLE common_file ADD CONSTRAINT FK_3C072E8173444FD5 FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE common_file ADD CONSTRAINT FK_3C072E81DE12AB56 FOREIGN KEY (created_by) REFERENCES user (id) ON DELETE SET NULL'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('common_file')) {
            $this->addSql('DROP TABLE common_file');
        }
    }
}
