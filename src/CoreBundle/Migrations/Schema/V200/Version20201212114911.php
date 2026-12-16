<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

class Version20201212114911 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Prepare access_url table for login-only URLs';
    }

    public function up(Schema $schema): void
    {
        // Version20170523105903 adds it first on a migration from 1.11
        if ($schema->getTable('access_url')->hasColumn('is_login_only')) {
            return;
        }

        $this->addSql('ALTER TABLE access_url ADD is_login_only TINYINT(1) DEFAULT 0 NOT NULL');
    }
}
