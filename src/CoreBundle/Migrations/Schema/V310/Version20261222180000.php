<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use RuntimeException;

final class Version20261222180000 extends AbstractMigrationChamilo
{
    private const array TABLES = [
        'c_student_publication' => 'c_assignment',
        'c_student_publication_assignment' => 'c_assignment_settings',
        'c_student_publication_comment' => 'c_assignment_comment',
        'c_student_publication_correction' => 'c_assignment_correction',
        'c_student_publication_follow' => 'c_assignment_follow',
        'c_student_publication_rel_document' => 'c_assignment_rel_document',
        'c_student_publication_rel_user' => 'c_assignment_rel_user',
        'c_peer_assessment_rel_student_publication' => 'c_peer_assessment_rel_assignment',
        'c_peer_autogroup_rel_student_publication' => 'c_peer_autogroup_rel_assignment',
    ];

    /**
     * All of them are INT DEFAULT NULL.
     */
    private const array COLUMNS = [
        'c_peer_assessment_rel_assignment' => [
            'student_publication_id' => 'assignment_id',
            'student_publication_folder_id' => 'assignment_folder_id',
        ],
        'c_peer_autogroup_rel_assignment' => [
            'student_publication_id' => 'assignment_id',
            'student_publication_parent_id' => 'assignment_parent_id',
            'student_publication_folder_id' => 'assignment_folder_id',
        ],
    ];

    /**
     * Doctrine derives the name of an index from the name of its table.
     */
    private const array INDEXES = [
        'c_assignment' => [
            'UNIQ_5246F7461BAD783F' => 'UNIQ_1C107DB91BAD783F',
            'IDX_5246F746727ACA70' => 'IDX_1C107DB9727ACA70',
            'IDX_5246F746A76ED395' => 'IDX_1C107DB9A76ED395',
            'IDX_5246F74637FE8223' => 'IDX_1C107DB937FE8223',
        ],
        'c_assignment_settings' => [
            'UNIQ_25687EB838B217A7' => 'UNIQ_BDD490C38B217A7',
        ],
        'c_assignment_comment' => [
            'UNIQ_35C509F61BAD783F' => 'UNIQ_2FCB76E1BAD783F',
            'IDX_35C509F6BB3453DB' => 'IDX_2FCB76EBB3453DB',
            'IDX_35C509F6A76ED395' => 'IDX_2FCB76EA76ED395',
        ],
        'c_assignment_correction' => [
            'UNIQ_B7309BBA1BAD783F' => 'UNIQ_617379FB1BAD783F',
        ],
        'c_assignment_follow' => [
            'uniq_student_publication_follow' => 'uniq_assignment_follow',
            'IDX_8FCA0D138B217A7' => 'IDX_E979C83A38B217A7',
            'IDX_8FCA0D1A76ED395' => 'IDX_E979C83AA76ED395',
        ],
        'c_assignment_rel_document' => [
            'IDX_BD6672A5BB3453DB' => 'IDX_1A0059F6BB3453DB',
            'IDX_BD6672A5C33F7837' => 'IDX_1A0059F6C33F7837',
        ],
        'c_assignment_rel_user' => [
            'IDX_2B007FA9BB3453DB' => 'IDX_D5E35D61BB3453DB',
            'IDX_2B007FA9A76ED395' => 'IDX_D5E35D61A76ED395',
        ],
        'c_peer_assessment_rel_assignment' => [
            'IDX_1B078BC7672C3733' => 'IDX_B435E528672C3733',
            'IDX_1B078BC72F50351C' => 'IDX_B435E528D19302F8',
            'IDX_1B078BC7FE54D947' => 'IDX_B435E528FE54D947',
        ],
        'c_peer_autogroup_rel_assignment' => [
            'IDX_52659CE4A76ED395' => 'IDX_1E8F3087A76ED395',
            'IDX_52659CE42F50351C' => 'IDX_1E8F3087D19302F8',
            'IDX_52659CE4FE54D947' => 'IDX_1E8F3087FE54D947',
        ],
    ];

    public function getDescription(): string
    {
        return 'Rename the student publication tables, columns and indexes to assignment.';
    }

    public function up(Schema $schema): void
    {
        $found = $this->renameTables($schema, self::TABLES);

        foreach ($found as $current => $table) {
            $this->renameColumnsAndIndexes($current, $table, self::COLUMNS[$current] ?? [], self::INDEXES[$current]);
        }
    }

    public function down(Schema $schema): void
    {
        $found = $this->renameTables($schema, array_flip(self::TABLES));

        foreach ($found as $current => $table) {
            $name = self::TABLES[$current];
            $this->renameColumnsAndIndexes(
                $current,
                $table,
                array_flip(self::COLUMNS[$name] ?? []),
                array_flip(self::INDEXES[$name])
            );
        }
    }

    /**
     * A single statement renames all the tables or none. The tables already renamed by an interrupted run are kept,
     * so the columns and indexes that were left can be completed.
     *
     * @param array<string, string> $names
     *
     * @return array<string, Table> the definition of each table, by its final name
     */
    private function renameTables(Schema $schema, array $names): array
    {
        $found = [];
        $renames = [];
        foreach ($names as $from => $to) {
            if ($schema->hasTable($from) && $schema->hasTable($to)) {
                throw new RuntimeException(\sprintf('Both %s and %s exist; no changes made. If %s is empty (for example after running doctrine:schema:update), drop it and run the migration again.', $from, $to, $to));
            }

            if ($schema->hasTable($from)) {
                $found[$to] = $schema->getTable($from);
                $renames[] = $from.' TO '.$to;
            } elseif ($schema->hasTable($to)) {
                $found[$to] = $schema->getTable($to);
            }
        }

        if ([] !== $renames) {
            $this->addSql('RENAME TABLE '.implode(', ', $renames));
        }

        return $found;
    }

    /**
     * CHANGE and ADD/DROP INDEX instead of RENAME COLUMN and RENAME INDEX, which MySQL 5.7 and MariaDB before 10.5 lack.
     *
     * @param array<string, string> $columns
     * @param array<string, string> $indexes
     */
    private function renameColumnsAndIndexes(string $name, Table $table, array $columns, array $indexes): void
    {
        $changes = [];
        foreach ($columns as $from => $to) {
            if ($table->hasColumn($from)) {
                $changes[] = \sprintf('CHANGE %s %s INT DEFAULT NULL', $from, $to);
            }
        }
        if ([] !== $changes) {
            $this->addSql('ALTER TABLE '.$name.' '.implode(', ', $changes));
        }

        $changes = [];
        foreach ($indexes as $from => $to) {
            if (!$table->hasIndex($from) || $table->hasIndex($to)) {
                continue;
            }

            $index = $table->getIndex($from);
            $changes[] = \sprintf('ADD %s %s (%s)', $index->isUnique() ? 'UNIQUE INDEX' : 'INDEX', $to, $this->indexColumns($index, $columns));
            $changes[] = 'DROP INDEX '.$from;
        }
        if ([] !== $changes) {
            $this->addSql('ALTER TABLE '.$name.' '.implode(', ', $changes));
        }
    }

    /**
     * @param array<string, string> $renamedColumns
     */
    private function indexColumns(Index $index, array $renamedColumns): string
    {
        return implode(', ', array_map(
            static fn (string $column): string => $renamedColumns[$column] ?? $column,
            $index->getUnquotedColumns()
        ));
    }
}
