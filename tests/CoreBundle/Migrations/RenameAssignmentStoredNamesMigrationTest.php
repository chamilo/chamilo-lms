<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261222190000;
use Chamilo\CourseBundle\Entity\CLpItem;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RenameAssignmentStoredNamesMigrationTest extends TestCase
{
    public function testItRenamesTheToolItsTypesAndItsSettings(): void
    {
        $queries = $this->queries('{"platform":"red","student_publication":"#FF8C00","my_student_publication":"x"}');

        self::assertContains(['UPDATE resource_type SET title = :new WHERE title = :old', ['new' => 'assignments_comments', 'old' => 'student_publications_comments']], $queries);
        self::assertContains(['UPDATE tool SET title = :new WHERE title = :old', ['new' => 'assignment', 'old' => 'student_publication']], $queries);
        self::assertContains(['UPDATE c_lp_item SET item_type = :new WHERE item_type = :old', ['new' => 'assignment', 'old' => 'student_publication']], $queries);
        self::assertContains(
            ['UPDATE settings SET title = IF(title = :old, :new, title), variable = :new WHERE variable = :old', ['new' => 'block_assignment_edition', 'old' => 'block_student_publication_edition']],
            $queries
        );
        // Only the whole name of the tool is replaced
        self::assertContains(
            ['UPDATE settings SET selected_value = ? WHERE id = ?', ['{"platform":"red","assignment":"#FF8C00","my_student_publication":"x"}', 7]],
            $queries
        );
    }

    public function testTheValueOfTheAdministratorReplacesTheDefaultOne(): void
    {
        $queries = array_column($this->queries(''), 0);
        $delete = array_keys(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'DELETE new_setting')));
        $update = array_keys(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'UPDATE settings SET title')));

        self::assertCount(6, $delete);
        self::assertSame(array_map(static fn (int $position): int => $position + 1, $delete), $update);
    }

    public function testAnItemOfAnOlderBackupGetsTheCurrentType(): void
    {
        self::assertSame('assignment', (new CLpItem())->setItemType('student_publication')->getItemType());
        self::assertSame('quiz', (new CLpItem())->setItemType('quiz')->getItemType());
    }

    /**
     * @return list<array{string, array<mixed>}>
     */
    private function queries(string $toolList): array
    {
        $schema = new Schema();
        foreach (['tool', 'c_lp_item'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $connection->method('fetchAllKeyValue')->willReturn([7 => $toolList]);

        $migration = new Version20261222190000($connection, new NullLogger());
        $migration->up($schema);

        return array_map(static fn ($query): array => [$query->getStatement(), $query->getParameters()], $migration->getSql());
    }
}
