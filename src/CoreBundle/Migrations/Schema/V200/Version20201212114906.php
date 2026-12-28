<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Later V200 migrations load sessions through the ORM, whose mapping includes the columns of the
 * subscription requests, which V310\Version20261228090000 only adds later.
 * Same definitions and guards, so that the later migration then leaves them as they are.
 */
final class Version20201212114906 extends AbstractMigrationChamilo
{
    private const array COLUMNS = [
        'subscription_request_mode' => 'SMALLINT DEFAULT 0 NOT NULL',
        'seats' => 'INT DEFAULT NULL',
        'teaching_hours' => 'INT DEFAULT NULL',
        'cost' => 'NUMERIC(10, 2) DEFAULT NULL',
        'subscription_terms' => 'LONGTEXT DEFAULT NULL',
        'induction_session_id' => 'INT DEFAULT NULL',
    ];

    public function getDescription(): string
    {
        return 'Add early the session subscription request columns that the V200 ORM hydration of sessions needs';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('session')) {
            return;
        }

        $table = $schema->getTable('session');
        foreach (self::COLUMNS as $column => $definition) {
            if (!$table->hasColumn($column)) {
                $this->addSql('ALTER TABLE session ADD '.$column.' '.$definition);
            }
        }
    }

    public function down(Schema $schema): void {}
}
