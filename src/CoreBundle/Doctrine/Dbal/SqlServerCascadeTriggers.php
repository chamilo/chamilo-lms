<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use LogicException;

/**
 * SQL Server (beta) only: does, with an INSTEAD OF DELETE trigger on the referenced table, what ON DELETE CASCADE and
 * ON DELETE SET NULL do on the other database systems.
 *
 * SQL Server refuses a foreign key that "may cause cycles or multiple cascade paths", and the platform has more of
 * them than it accepts. The application deletes a parent row and counts on the database for its children (a user and
 * its resource node, a course and everything of it), so the PortableSchemaListener gives every cascading key the
 * action NO ACTION and marks it with OPTION. The platform (SqlServerCascadePlatform) asks this class for the triggers
 * once the tables exist.
 *
 * The trigger of a table collects the rows that go (the deleted ones, and for a key that references its own table the
 * rows below them, the tree of the resource nodes), removes or nulls the rows that reference them and deletes them.
 * What it deletes in the other tables fires their own trigger. It does nothing when no row is deleted, so a chain of
 * tables costs nothing where there is nothing to remove, and stays far from the 32 levels of nested triggers.
 *
 * The triggers are created with the tables, from the whole schema: a table added later, or a key added later to a table
 * that exists, does not change the trigger of its parent (a key whose parent is not among the tables created throws, so
 * that the cascade is not lost without a word).
 *
 * One statement per trigger, on a single line, as the other statements of a schema dump.
 */
final class SqlServerCascadeTriggers
{
    /**
     * Option of a foreign key: the ON DELETE action that the trigger of the referenced table does in place of SQL Server.
     */
    public const OPTION = 'chamilo_emulated_on_delete';

    public const CASCADE = 'CASCADE';

    public const SET_NULL = 'SET NULL';

    /**
     * @param list<Table> $tables
     *
     * @return list<string>
     */
    public static function createSql(array $tables, AbstractPlatform $platform): array
    {
        $byName = [];
        foreach ($tables as $table) {
            $byName[strtolower($table->getName())] = $table;
        }

        /** @var array<string, list<array{Table, ForeignKeyConstraint, string}>> $emulated by the name of the referenced table */
        $emulated = [];
        foreach ($tables as $table) {
            foreach ($table->getForeignKeys() as $foreignKey) {
                $action = $foreignKey->hasOption(self::OPTION) ? (string) $foreignKey->getOption(self::OPTION) : '';
                if (!\in_array($action, [self::CASCADE, self::SET_NULL], true)) {
                    continue;
                }
                $parent = strtolower($foreignKey->getForeignTableName());
                if (!isset($byName[$parent])) {
                    throw new LogicException('The key '.$foreignKey->getName().' of '.$table->getName().' has to '.$action.' on the rows of '.$foreignKey->getForeignTableName().', which is not among the tables created: its trigger would be lost. Create the schema as a whole, or write the trigger of that table by hand.');
                }
                $emulated[$parent][] = [$table, $foreignKey, $action];
            }
        }

        ksort($emulated);
        $statements = [];
        foreach ($emulated as $parentName => $keys) {
            $statements[] = self::triggerOf($byName[$parentName], $keys, $platform);
        }

        return $statements;
    }

    /**
     * @param list<array{Table, ForeignKeyConstraint, string}> $keys
     */
    private static function triggerOf(Table $parent, array $keys, AbstractPlatform $platform): string
    {
        $primaryKey = $parent->getPrimaryKey();
        if (null === $primaryKey) {
            throw new LogicException('The table '.$parent->getName().' is referenced by a cascading key and has no primary key: its trigger cannot find the rows that go.');
        }

        $pkColumns = $primaryKey->getColumns();
        $pk = array_map(static fn (string $column): string => $parent->getColumn($column)->getQuotedName($platform), $pkColumns);
        $declarations = [];
        foreach ($pkColumns as $position => $column) {
            $definition = $parent->getColumn($column);
            $type = $definition->getType();
            // The ids are copied in: an IDENTITY column of a table variable would refuse them. A text key keeps the
            // collation of the database, not the one of tempdb, so that it compares with the columns of the tables.
            $declarations[] = $pk[$position].' '.$type->getSQLDeclaration(['autoincrement' => false] + $definition->toArray(), $platform).' NOT NULL'
                .($type instanceof StringType || $type instanceof TextType ? ' COLLATE DATABASE_DEFAULT' : '');
        }
        $pkList = implode(', ', $pk);
        $parentQuoted = $parent->getQuotedName($platform);
        $parentName = strtolower($parent->getName());

        usort($keys, static fn (array $a, array $b): int => [$a[0]->getName(), (string) $a[1]->getName()] <=> [$b[0]->getName(), (string) $b[1]->getName()]);

        $selfCascades = [];
        $steps = [];
        foreach ($keys as [$child, $foreignKey, $action]) {
            $isSelf = strtolower($child->getName()) === $parentName;
            $local = $foreignKey->getQuotedLocalColumns($platform);
            $foreign = $foreignKey->getQuotedForeignColumns($platform);
            $onPrimaryKey = $foreign === $pk;

            if ($isSelf && self::CASCADE === $action) {
                if (!$onPrimaryKey) {
                    throw new LogicException('The key '.$foreignKey->getName().' of '.$parent->getName().' cascades to its own table on columns that are not the primary key.');
                }
                // The rows below the rows collected so far: the child row holds the key of its parent row.
                $selfCascades[] = 'SELECT '.self::prefixed('c', $pk).' FROM '.$parentQuoted.' AS c INNER JOIN @ids AS t ON '
                    .self::equal('c', $local, 't', $pk);

                continue;
            }

            $childQuoted = $child->getQuotedName($platform);
            [$join, $where] = $onPrimaryKey
                ? [' INNER JOIN @ids AS i ON '.self::equal('c', $local, 'i', $pk), '']
                : [
                    ' INNER JOIN '.$parentQuoted.' AS p ON '.self::equal('c', $local, 'p', $foreign)
                        .' INNER JOIN @ids AS i ON '.self::equal('p', $pk, 'i', $pk),
                    '',
                ];

            if (self::CASCADE === $action) {
                $steps[] = 'DELETE c FROM '.$childQuoted.' AS c'.$join.$where.';';

                continue;
            }

            // SET NULL. A row of the same table that goes anyway needs no update.
            $keep = $isSelf ? ' WHERE NOT EXISTS (SELECT 1 FROM @ids AS d WHERE '.self::equal('d', $pk, 'c', $pk).')' : '';
            $set = implode(', ', array_map(static fn (string $column): string => 'c.'.$column.' = NULL', $local));
            $steps[] = 'UPDATE c SET '.$set.' FROM '.$childQuoted.' AS c'.$join.$keep.';';
        }

        // The rows that go: the deleted ones, and for a key that references its own table the rows below them. Each pass
        // adds only the ids not collected yet, so a loop in the data (a row under one of its own descendants) ends the
        // pass that finds nothing new instead of recursing for ever, and a tree can be as deep as it is.
        $collect = 'INSERT INTO @ids ('.$pkList.') SELECT '.$pkList.' FROM deleted;';
        if ([] !== $selfCascades) {
            $collect .= ' WHILE @@ROWCOUNT > 0 INSERT INTO @ids ('.$pkList.') SELECT '.self::prefixed('x', $pk).' FROM ('
                .implode(' UNION ', $selfCascades).') AS x WHERE NOT EXISTS (SELECT 1 FROM @ids AS d WHERE '.self::equal('d', $pk, 'x', $pk).');';
        }

        return 'CREATE TRIGGER '.self::identifier('chamilo_cascade_'.$parent->getName()).' ON '.$parentQuoted.' INSTEAD OF DELETE AS BEGIN '
            .'SET NOCOUNT ON; IF NOT EXISTS (SELECT 1 FROM deleted) RETURN; '
            .'DECLARE @ids TABLE ('.implode(', ', $declarations).', PRIMARY KEY ('.$pkList.')); '
            .$collect.' '
            .implode(' ', $steps).' '
            .'DELETE p FROM '.$parentQuoted.' AS p INNER JOIN @ids AS i ON '.self::equal('p', $pk, 'i', $pk).'; '
            .'END';
    }

    /**
     * @param list<string> $columns
     */
    private static function prefixed(string $alias, array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => $alias.'.'.$column, $columns));
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function equal(string $leftAlias, array $left, string $rightAlias, array $right): string
    {
        $conditions = [];
        foreach ($left as $position => $column) {
            $conditions[] = $leftAlias.'.'.$column.' = '.$rightAlias.'.'.$right[$position];
        }

        return implode(' AND ', $conditions);
    }

    private static function identifier(string $name): string
    {
        return '['.str_replace(']', ']]', $name).']';
    }
}
