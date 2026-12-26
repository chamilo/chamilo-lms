<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerCascadePlatform;
use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerCascadeTriggers;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The triggers that replace ON DELETE CASCADE and SET NULL on SQL Server: what they say for a few shapes of keys.
 * What they do to rows is checked against a real SQL Server (the suite of the repositories).
 */
final class SqlServerCascadeTriggersTest extends TestCase
{
    private function platform(): SqlServerCascadePlatform
    {
        return new SqlServerCascadePlatform();
    }

    /**
     * @return list<string>
     */
    private function triggers(Schema $schema): array
    {
        return SqlServerCascadeTriggers::createSql(array_values($schema->getTables()), $this->platform());
    }

    private function node(Schema $schema): void
    {
        $node = $schema->createTable('node');
        $node->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $node->addColumn('parent_id', Types::INTEGER, ['notnull' => false]);
        $node->setPrimaryKey(['id']);
        $node->addForeignKeyConstraint('node', ['parent_id'], ['id'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_node_parent');
    }

    public function testATableWithoutAMarkedKeyGetsNoTrigger(): void
    {
        $schema = new Schema();
        $this->node($schema);
        $child = $schema->createTable('doc');
        $child->addColumn('id', Types::INTEGER);
        $child->addColumn('node_id', Types::INTEGER);
        $child->setPrimaryKey(['id']);
        // No marker: a key that restricts, or one that the other platforms never cascaded
        $child->addForeignKeyConstraint('node', ['node_id'], ['id'], [], 'fk_doc_node');

        $triggers = $this->triggers($schema);

        $this->assertCount(1, $triggers, 'Only the self-reference of node is marked');
        $this->assertStringContainsString('ON node INSTEAD OF DELETE', $triggers[0]);
        $this->assertStringNotContainsString('doc', $triggers[0]);
    }

    public function testASelfReferenceCollectsTheTreeBelowTheDeletedRowsWithoutRecursingOnALoop(): void
    {
        $schema = new Schema();
        $this->node($schema);

        $trigger = $this->triggers($schema)[0];

        $this->assertStringStartsWith('CREATE TRIGGER [chamilo_cascade_node] ON node INSTEAD OF DELETE AS BEGIN SET NOCOUNT ON;', $trigger);
        $this->assertStringContainsString('IF NOT EXISTS (SELECT 1 FROM deleted) RETURN;', $trigger, 'Nothing to do, nothing nested');
        $this->assertStringContainsString('DECLARE @ids TABLE (id INT NOT NULL, PRIMARY KEY (id));', $trigger);
        $this->assertStringContainsString(
            'INSERT INTO @ids (id) SELECT id FROM deleted; WHILE @@ROWCOUNT > 0 INSERT INTO @ids (id) SELECT x.id FROM '
            .'(SELECT c.id FROM node AS c INNER JOIN @ids AS t ON c.parent_id = t.id) AS x WHERE NOT EXISTS (SELECT 1 FROM @ids AS d WHERE d.id = x.id);',
            $trigger,
            'Each pass adds only the ids not collected yet: a row under one of its own descendants ends the loop'
        );
        $this->assertStringNotContainsString('MAXRECURSION', $trigger, 'No recursion that a loop in the data could keep going for ever');
        $this->assertStringEndsWith('DELETE p FROM node AS p INNER JOIN @ids AS i ON p.id = i.id; END', $trigger);
        $this->assertStringNotContainsString("\n", $trigger);
    }

    public function testACascadeDeletesTheChildrenAndASetNullNullsThem(): void
    {
        $schema = new Schema();
        $this->node($schema);
        $doc = $schema->createTable('doc');
        $doc->addColumn('id', Types::INTEGER);
        $doc->addColumn('node_id', Types::INTEGER);
        $doc->addColumn('owner_node_id', Types::INTEGER, ['notnull' => false]);
        $doc->setPrimaryKey(['id']);
        $doc->addForeignKeyConstraint('node', ['node_id'], ['id'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_doc_node');
        $doc->addForeignKeyConstraint('node', ['owner_node_id'], ['id'], [SqlServerCascadeTriggers::OPTION => 'SET NULL'], 'fk_doc_owner');

        $trigger = $this->triggers($schema)[0];

        $this->assertStringContainsString('DELETE c FROM doc AS c INNER JOIN @ids AS i ON c.node_id = i.id;', $trigger);
        $this->assertStringContainsString('UPDATE c SET c.owner_node_id = NULL FROM doc AS c INNER JOIN @ids AS i ON c.owner_node_id = i.id;', $trigger);
        $this->assertLessThan(
            strpos($trigger, 'DELETE p FROM node'),
            strpos($trigger, 'DELETE c FROM doc'),
            'The children go before the rows they reference'
        );
    }

    public function testAReservedWordTableIsQuotedAndSoIsItsTrigger(): void
    {
        $schema = new Schema();
        $user = $schema->createTable('user');
        $user->addColumn('id', Types::INTEGER);
        $user->setPrimaryKey(['id']);
        $message = $schema->createTable('message');
        $message->addColumn('id', Types::INTEGER);
        $message->addColumn('user_id', Types::INTEGER);
        $message->setPrimaryKey(['id']);
        $message->addForeignKeyConstraint('user', ['user_id'], ['id'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_message_user');

        $trigger = $this->triggers($schema)[0];

        $this->assertStringContainsString('ON [user] INSTEAD OF DELETE', $trigger);
        $this->assertStringContainsString('DELETE p FROM [user] AS p', $trigger);
    }

    public function testACompositeKeyAndAKeyOnAnotherColumnThanThePrimaryKey(): void
    {
        $schema = new Schema();
        $pair = $schema->createTable('pair');
        $pair->addColumn('a', Types::INTEGER);
        $pair->addColumn('b', Types::INTEGER);
        $pair->addColumn('code', Types::STRING, ['length' => 20]);
        $pair->setPrimaryKey(['a', 'b']);
        $pair->addUniqueIndex(['code']);
        $byPair = $schema->createTable('by_pair');
        $byPair->addColumn('id', Types::INTEGER);
        $byPair->addColumn('pair_a', Types::INTEGER);
        $byPair->addColumn('pair_b', Types::INTEGER);
        $byPair->setPrimaryKey(['id']);
        $byPair->addForeignKeyConstraint('pair', ['pair_a', 'pair_b'], ['a', 'b'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_by_pair');
        $byCode = $schema->createTable('by_code');
        $byCode->addColumn('id', Types::INTEGER);
        $byCode->addColumn('pair_code', Types::STRING, ['length' => 20]);
        $byCode->setPrimaryKey(['id']);
        $byCode->addForeignKeyConstraint('pair', ['pair_code'], ['code'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_by_code');

        $trigger = $this->triggers($schema)[0];

        $this->assertStringContainsString('DECLARE @ids TABLE (a INT NOT NULL, b INT NOT NULL, PRIMARY KEY (a, b));', $trigger);
        $this->assertStringContainsString('DELETE c FROM by_pair AS c INNER JOIN @ids AS i ON c.pair_a = i.a AND c.pair_b = i.b;', $trigger);
        $this->assertStringContainsString(
            'DELETE c FROM by_code AS c INNER JOIN pair AS p ON c.pair_code = p.code INNER JOIN @ids AS i ON p.a = i.a AND p.b = i.b;',
            $trigger,
            'A key on a column that is not the primary key goes through the referenced row'
        );
    }

    public function testAMarkedKeyWhoseParentIsNotAmongTheTablesIsRefusedNotSkipped(): void
    {
        $schema = new Schema();
        $child = $schema->createTable('child');
        $child->addColumn('id', Types::INTEGER);
        $child->addColumn('parent_id', Types::INTEGER);
        $child->setPrimaryKey(['id']);
        $child->addForeignKeyConstraint('elsewhere', ['parent_id'], ['code'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_child_elsewhere');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('elsewhere');

        $this->triggers($schema);
    }

    public function testAKeyOnATableThatAlreadyExistsExtendsItsTrigger(): void
    {
        $schema = new Schema();
        $child = $schema->createTable('plugin_log');
        $child->addColumn('id', Types::INTEGER);
        $child->addColumn('c_id', Types::INTEGER);
        $child->addColumn('exe_id', Types::INTEGER, ['notnull' => false]);
        $child->setPrimaryKey(['id']);
        $child->addForeignKeyConstraint('course', ['c_id'], ['id'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_log_course');
        $child->addForeignKeyConstraint('attempt', ['exe_id'], ['id'], [SqlServerCascadeTriggers::OPTION => 'SET NULL'], 'fk_log_attempt');

        [$attempt, $course] = $this->triggers($schema);

        $this->assertStringContainsString("OBJECT_ID(N'[chamilo_cascade_course]', N'TR')", $course);
        // The step is skipped once the plugin table is dropped, and added only once.
        $this->assertStringContainsString("IF OBJECT_ID(N''plugin_log'', N''U'') IS NOT NULL DELETE c FROM plugin_log AS c", str_replace("N'/* plugin_log.c_id */", '', $course));
        $this->assertStringContainsString("IF CHARINDEX(N'/* plugin_log.c_id */', @definition) = 0", $course);
        $this->assertStringContainsString('UPDATE c SET c.exe_id = NULL FROM plugin_log AS c', $attempt);
    }

    public function testAReferencedTableWithoutAPrimaryKeyIsRefusedNotSkipped(): void
    {
        $schema = new Schema();
        $loose = $schema->createTable('loose');
        $loose->addColumn('code', Types::STRING, ['length' => 20]);
        $loose->addUniqueIndex(['code']);
        $child = $schema->createTable('child');
        $child->addColumn('id', Types::INTEGER);
        $child->addColumn('loose_code', Types::STRING, ['length' => 20]);
        $child->setPrimaryKey(['id']);
        $child->addForeignKeyConstraint('loose', ['loose_code'], ['code'], [SqlServerCascadeTriggers::OPTION => 'CASCADE'], 'fk_child_loose');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('loose');

        $this->triggers($schema);
    }

    public function testThePlatformAddsTheTriggersAfterTheTablesAndNothingElse(): void
    {
        $schema = new Schema();
        $this->node($schema);
        $tables = array_values($schema->getTables());

        $plain = (new SQLServerPlatform())->getCreateTablesSQL($tables);
        $ours = $this->platform()->getCreateTablesSQL($tables);

        $this->assertSame($plain, \array_slice($ours, 0, \count($plain)), 'The tables and the keys are the ones of SQL Server');
        $this->assertCount(\count($plain) + 1, $ours);
        $this->assertStringStartsWith('CREATE TRIGGER', $ours[array_key_last($ours)]);
    }
}
