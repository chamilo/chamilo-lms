<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261210160000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add independent Open Badges 3 issuer identities and immutable credential records.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('open_badge3_issuer')) {
            $this->addSql('CREATE TABLE open_badge3_issuer (portal_id INT NOT NULL, origin VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL, key_fingerprint VARCHAR(64) NOT NULL, public_jwk JSON NOT NULL, status_jwt LONGTEXT NOT NULL, status_valid_until DATETIME NOT NULL, UNIQUE INDEX uniq_ob3_origin (origin), UNIQUE INDEX uniq_ob3_key (key_fingerprint), PRIMARY KEY(portal_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT=DYNAMIC');
        }
        if (!$schema->hasTable('open_badge3_issued_credential')) {
            $this->addSql('CREATE TABLE open_badge3_issued_credential (token VARCHAR(64) NOT NULL, issuer_id INT NOT NULL, assignment_id INT NOT NULL, owner_id INT NOT NULL, owner_uuid VARCHAR(36) NOT NULL, status_index INT NOT NULL, jwt LONGTEXT NOT NULL, achievement_key VARCHAR(64) NOT NULL, achievement JSON NOT NULL, image_base64 LONGTEXT NOT NULL, issued_at DATETIME NOT NULL, revoked_at DATETIME DEFAULT NULL, UNIQUE INDEX uniq_ob3_assignment (issuer_id, assignment_id), UNIQUE INDEX uniq_ob3_status (issuer_id, status_index), INDEX idx_ob3_achievement (issuer_id, achievement_key), INDEX idx_ob3_owner (issuer_id, owner_id), PRIMARY KEY(token), CONSTRAINT FK_OB3_ISSUER FOREIGN KEY (issuer_id) REFERENCES open_badge3_issuer (portal_id) ON DELETE RESTRICT) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT=DYNAMIC');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Issued credentials and revocation history must not be deleted by a rollback.');
    }
}
