<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261229170000 extends AbstractMigrationChamilo
{
    /**
     * Table => [index name, column].
     */
    private const array INDEXES = [
        'track_e_downloads' => ['idx_ted_down_date', 'down_date'],
        'track_e_exercises' => ['idx_tee_exe_date', 'exe_date'],
    ];

    public function getDescription(): string
    {
        return 'Add an index on track_e_downloads.down_date and track_e_exercises.exe_date, to count the recent rows without reading the whole table.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $table => [$index, $column]) {
            // An administrator may have added it already.
            if (!$schema->getTable($table)->hasIndex($index)) {
                $this->addSql("CREATE INDEX $index ON $table ($column)");
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::INDEXES as $table => [$index]) {
            if ($schema->getTable($table)->hasIndex($index)) {
                $this->addSql("DROP INDEX $index ON $table");
            }
        }
    }
}
