<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/** Prepare the current User mapping before earlier ORM reads; V310/Version20261203231000 is the canonical addition. */
final class Version20170523105902 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early temporary password columns for current User ORM mapping';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('user')) {
            return;
        }

        $table = $schema->getTable('user');
        if (!$table->hasColumn('must_change_password')) {
            $this->addSql('ALTER TABLE user ADD must_change_password TINYINT(1) NOT NULL DEFAULT 0');
        }
        if (!$table->hasColumn('password_temporary_expires_at')) {
            $this->addSql('ALTER TABLE user ADD password_temporary_expires_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void {}
}
