<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Any migration that loads AccessUrl through the ORM, directly or through a shared service (the current URL of
 * SettingsManager or AccessUrlHelper, a relation of a course, a category or a user), reads is_login_only, which
 * Version20201212114911 only adds for real. A migration from 1.11 failed on "t0.is_login_only" after
 * Version20180319145700. This one runs at the start of the directory, with the same definition and guard.
 */
final class Version20170523105903 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add early the login-only flag of access URLs that the V200 ORM reads of AccessUrl need';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('access_url') && !$schema->getTable('access_url')->hasColumn('is_login_only')) {
            $this->addSql('ALTER TABLE access_url ADD is_login_only TINYINT(1) DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void {}
}
