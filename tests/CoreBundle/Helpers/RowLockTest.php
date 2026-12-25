<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\RowLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use PHPUnit\Framework\TestCase;

/**
 * The raw SELECTs that serialise concurrent writers ("FOR UPDATE") must keep their exact MySQL/MariaDB text, must
 * not send an unsupported clause to SQLite, and must name the locked table on PostgreSQL when the query has an outer
 * join (PostgreSQL refuses "FOR UPDATE" on the nullable side of a LEFT JOIN).
 */
final class RowLockTest extends TestCase
{
    private function connection(AbstractPlatform $platform): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        return $connection;
    }

    public function testMySqlAndMariaDbKeepTheLegacyClauseAndIgnoreTheAlias(): void
    {
        foreach ([new MySQLPlatform(), new MariaDBPlatform()] as $platform) {
            $this->assertSame(' FOR UPDATE', RowLock::forUpdate($this->connection($platform)));
            $this->assertSame(' FOR UPDATE', RowLock::forUpdate($this->connection($platform), 'a'));
        }
    }

    public function testPostgreSqlLocksOnlyTheNamedTableWhenAnAliasIsGiven(): void
    {
        $connection = $this->connection(new PostgreSQLPlatform());

        $this->assertSame(' FOR UPDATE', RowLock::forUpdate($connection));
        $this->assertSame(' FOR UPDATE OF scu', RowLock::forUpdate($connection, 'scu'));
    }

    public function testAnUnsafeAliasIsNeverSpliced(): void
    {
        $this->assertSame(' FOR UPDATE', RowLock::forUpdate($this->connection(new PostgreSQLPlatform()), 'a; DROP TABLE x'));
    }

    public function testOracleDoesNotLimitALockedRead(): void
    {
        $oracle = $this->connection(new OraclePlatform());

        $this->assertSame(' FOR UPDATE', RowLock::limit($oracle, 5, RowLock::forUpdate($oracle)));
        $this->assertSame(' LIMIT 5', RowLock::limit($oracle, 5, ''), 'A read without lock keeps its limit.');
        $this->assertSame(' LIMIT 5 FOR UPDATE', RowLock::limit($this->connection(new MySQLPlatform()), 5, ' FOR UPDATE'));
    }

    public function testPlatformsWithoutRowLocksGetNoClause(): void
    {
        $this->assertSame('', RowLock::forUpdate($this->connection(new SqlitePlatform()), 'a'));
        $this->assertSame('', RowLock::forUpdate($this->connection(new SQLServerPlatform())));
    }
}
