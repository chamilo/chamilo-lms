<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/** Canonical addition; early migrations in V200, V210, V300 and V310 may have added these columns already. */
final class Version20261203231000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add explicit temporary password state to the user table';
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
