<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261211000000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Record immutable academic scope and audit cancellation of pending Open Badges 3 requests.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE open_badge3_issued_credential ADD source_skill_id INT DEFAULT NULL, ADD source_course_id INT DEFAULT NULL, ADD source_session_id INT DEFAULT NULL, ADD UNIQUE INDEX uniq_ob3_academic_scope (issuer_id, owner_uuid, source_skill_id, source_course_id, source_session_id)');
        $this->addSql('ALTER TABLE open_badge3_operation ADD cancelled_by_id INT DEFAULT NULL, ADD cancelled_by_uuid VARCHAR(36) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Academic identity and cancellation audit history must not be discarded.');
    }
}
