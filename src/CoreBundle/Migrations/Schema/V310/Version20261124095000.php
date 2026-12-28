<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Version20261124100000 loads and saves forum posts through the ORM, which may load their session with
 * the current mapping. A platform past V200 never runs V200\Version20201212114906.
 * V310\Version20261228090000 adds these columns for real.
 */
final class Version20261124095000 extends AbstractMigrationChamilo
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
        return 'Add early the session subscription request columns that the forum posts migration needs to load sessions';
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
