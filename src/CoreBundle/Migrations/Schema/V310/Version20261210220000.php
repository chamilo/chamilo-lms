<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261210220000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Retain Open Badges 3 public keys and administrative operation history.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('open_badge3_signing_key')) {
            $this->addSql('CREATE TABLE open_badge3_signing_key (fingerprint VARCHAR(64) NOT NULL, portal_id INT NOT NULL, public_jwk JSON NOT NULL, registered_at DATETIME NOT NULL, INDEX idx_ob3_key_portal (portal_id), PRIMARY KEY(fingerprint)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT=DYNAMIC');
        }
        if (!$schema->hasTable('open_badge3_operation')) {
            $this->addSql('CREATE TABLE open_badge3_operation (id VARCHAR(32) NOT NULL, portal_id INT NOT NULL, actor_id INT NOT NULL, actor_uuid VARCHAR(36) NOT NULL, action VARCHAR(10) NOT NULL, target VARCHAR(64) NOT NULL, approval_hash VARCHAR(64) DEFAULT NULL, state VARCHAR(12) NOT NULL, requested_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, INDEX idx_ob3_operation_queue (portal_id, state, requested_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT=DYNAMIC');
        }
        $this->addSql('INSERT INTO open_badge3_signing_key (fingerprint, portal_id, public_jwk, registered_at) SELECT i.key_fingerprint, i.portal_id, i.public_jwk, UTC_TIMESTAMP() FROM open_badge3_issuer i WHERE NOT EXISTS (SELECT 1 FROM open_badge3_signing_key k WHERE k.fingerprint = i.key_fingerprint)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Historical keys and administrative audit records must not be deleted.');
    }
}
