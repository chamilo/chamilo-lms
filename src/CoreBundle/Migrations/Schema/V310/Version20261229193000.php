<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261229193000 extends AbstractMigrationChamilo
{
    /**
     * Table => index name => columns.
     *
     * Only the first 100 characters of the texts are indexed: a table that comes from an old version can still have a
     * row format that limits an indexed column to 767 bytes.
     */
    private const array INDEXES = [
        'track_e_login_record' => [
            'idx_telr_login_date' => 'login_date',
            'idx_telr_username_date' => 'username(100), login_date',
        ],
        'track_e_default' => [
            'idx_ted_event_type_date' => 'default_event_type(100), default_date',
        ],
    ];

    public function getDescription(): string
    {
        return 'Add indexes to track_e_login_record and track_e_default, to find the recent failed logins and the events of a type without reading the whole table.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $index => $columns) {
                // An administrator may have added it already.
                if (!$schema->getTable($table)->hasIndex($index)) {
                    $this->addSql("CREATE INDEX $index ON $table ($columns)");
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $index) {
                if ($schema->getTable($table)->hasIndex($index)) {
                    $this->addSql("DROP INDEX $index ON $table");
                }
            }
        }
    }
}
