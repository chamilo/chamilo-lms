<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins the schema work of the NotebookTeacher plugin (fresh install in database.php, the student_id column added by
 * update() to a table of an older version), run in a child process because DDL breaks the DAMA savepoint.
 */
final class NotebookTeacherDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    private const FRESH_COLUMNS = [
        'id integer unsigned NOT NULL auto_increment',
        'c_id integer unsigned NOT NULL',
        'session_id integer unsigned NOT NULL',
        'user_id integer unsigned NOT NULL',
        'student_id integer unsigned NOT NULL',
        'course string length=255 NOT NULL',
        'title text length=0 NOT NULL',
        'description text length=0 NOT NULL',
        'creation_date datetime length=0 NOT NULL',
        'update_date datetime length=0 NOT NULL',
        'status integer unsigned NOT NULL',
    ];

    public static function tearDownAfterClass(): void
    {
        self::dropPluginDdlTables();
        parent::tearDownAfterClass();
    }

    public function testFreshInstallCreatesTheTableWithTheStudentColumn(): void
    {
        $table = self::runDdlScenario('notebook_fresh')['table'];

        $this->assertSame(self::FRESH_COLUMNS, $table['columns']);
        $this->assertContains('PRIMARY PRIMARY (id)', $table['indexes']);
        $this->assertCount(1, preg_grep('/^INDEX .* \(c_id\)$/', $table['indexes']), 'the c_id lookup index');
    }

    public function testUpdateAddsTheStudentColumnToATableOfAnOlderVersionAndKeepsItsRows(): void
    {
        $result = self::runDdlScenario('notebook_update');

        $this->assertStringNotContainsString('student_id', $result['fatal']);
        $columns = $result['table']['columns'];
        $fresh = array_values(array_filter(self::FRESH_COLUMNS, static fn (string $c): bool => !str_starts_with($c, 'student_id')));
        $this->assertContains('student_id integer unsigned NOT NULL default=\'0\'', $columns, 'the new column is unsigned and mandatory, 0 by default');
        $this->assertSame(
            $fresh,
            array_values(array_filter($columns, static fn (string $c): bool => !str_starts_with($c, 'student_id'))),
            'the other columns are untouched'
        );
        $this->assertSame([0], $result['studentIds'], 'the existing row gets 0 as student');
        $this->assertContains('PRIMARY PRIMARY (id)', $result['table']['indexes']);
    }

    public function testUpdateLeavesATableThatAlreadyHasTheStudentColumnAlone(): void
    {
        $result = self::runDdlScenario('notebook_update_noop');

        $this->assertStringNotContainsString('student_id', $result['fatal']);
        $this->assertSame(self::FRESH_COLUMNS, $result['table']['columns']);
        $this->assertSame([42], $result['studentIds'], 'the stored student is not reset');
    }
}
