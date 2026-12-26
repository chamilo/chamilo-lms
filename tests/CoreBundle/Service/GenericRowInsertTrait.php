<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * Inserts a row into any table from information_schema: the given values are used, every other NOT NULL column
 * without default gets a filler (0, a fixed date, "sv3<seq>"). Needs conn() (RawReportingFixturesTrait) and the
 * test to switch foreign keys off when the parents do not matter. Filler strings are unique per call, so unique
 * keys on text columns do not collide.
 */
trait GenericRowInsertTrait
{
    private int $fillSeq = 0;

    private function insert(string $table, array $values): void
    {
        $columns = $this->conn()->createSchemaManager()->introspectTable($table)->getColumns();
        $this->assertNotEmpty($columns, "Table {$table} must exist");
        $names = [];
        $params = [];
        foreach ($columns as $column) {
            // Oracle lists the names in upper case, the values are given by the lower case name.
            $n = strtolower($column->getName());
            if (\array_key_exists($n, $values)) {
                $names[] = $this->conn()->quoteIdentifier($n);
                $params[] = $values[$n];

                continue;
            }
            if ($column->getAutoincrement() || !$column->getNotnull() || null !== $column->getDefault()) {
                continue;
            }
            $names[] = $this->conn()->quoteIdentifier($n);
            $params[] = $this->filler($column, ++$this->fillSeq);
        }
        $this->conn()->executeStatement(
            'INSERT INTO '.$this->conn()->quoteIdentifier($table).' ('.implode(', ', $names).') VALUES ('.implode(', ', array_fill(0, \count($params), '?')).')',
            $params
        );
    }

    private function filler(Column $column, int $seq): mixed
    {
        $type = Type::lookupName($column->getType());

        return match (true) {
            \in_array($type, [Types::INTEGER, Types::BIGINT, Types::SMALLINT, Types::FLOAT, Types::DECIMAL, Types::BOOLEAN], true) => 0,
            Types::DATE_MUTABLE === $type || Types::DATE_IMMUTABLE === $type => '2020-01-01',
            \in_array($type, [Types::DATETIME_MUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIMETZ_MUTABLE, Types::DATETIMETZ_IMMUTABLE], true) => '2020-01-01 00:00:00',
            Types::JSON === $type => '[]',
            \in_array($type, [Types::GUID, 'uuid'], true) && ($this->conn()->getDatabasePlatform() instanceof PostgreSQLPlatform || $this->conn()->getDatabasePlatform() instanceof SQLServerPlatform) => Uuid::v4()->toRfc4122(),
            \in_array($type, [Types::BINARY, Types::BLOB], true) => 'x'.$seq,
            default => 'sv3'.$seq,
        };
    }
}
