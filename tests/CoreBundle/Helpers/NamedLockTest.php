<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use ArrayObject;
use Chamilo\CoreBundle\Helpers\NamedLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use PHPUnit\Framework\TestCase;

/**
 * The cross-process locks (survey publication, BuyCourses lifecycle) ask the database for a named lock: GET_LOCK on
 * MySQL/MariaDB (unchanged), advisory locks on PostgreSQL, a lock file on SQL Server and Oracle, nothing on SQLite.
 */
final class NamedLockTest extends TestCase
{
    /**
     * @param list<mixed>                            $results what each fetchOne() returns, in order
     * @param ArrayObject<int, array{string, array}> $calls   receives each (sql, params) asked to the connection
     */
    private function connection(AbstractPlatform $platform, array $results, ArrayObject $calls): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql, array $params = []) use ($calls, &$results) {
            $calls[] = [$sql, $params];

            return array_shift($results);
        });

        return $connection;
    }

    public function testMySqlKeepsGetLockAndReleaseLock(): void
    {
        $calls = new ArrayObject();
        $connection = $this->connection(new MySQLPlatform(), ['1', '0', 1], $calls);

        $this->assertTrue(NamedLock::acquire($connection, 'name', 5));
        $this->assertFalse(NamedLock::acquire($connection, 'name'));
        NamedLock::release($connection, 'name');

        $this->assertSame([['SELECT GET_LOCK(?, ?)', ['name', 5]], ['SELECT GET_LOCK(?, ?)', ['name', 0]], ['SELECT RELEASE_LOCK(?)', ['name']]], $calls->getArrayCopy());
    }

    public function testPostgreSqlUsesAdvisoryLocksAndGivesUpAfterTheTimeout(): void
    {
        $calls = new ArrayObject();
        $connection = $this->connection(new PostgreSQLPlatform(), [true, false, true], $calls);

        $this->assertTrue(NamedLock::acquire($connection, 'name'));
        $this->assertFalse(NamedLock::acquire($connection, 'name'));
        NamedLock::release($connection, 'name');

        $this->assertSame([['SELECT pg_try_advisory_lock(hashtext(?))', ['name']], ['SELECT pg_try_advisory_lock(hashtext(?))', ['name']], ['SELECT pg_advisory_unlock(hashtext(?))', ['name']]], $calls->getArrayCopy());
    }

    public function testPostgreSqlWaitsForTheLockWithinTheTimeout(): void
    {
        $calls = new ArrayObject();
        $connection = $this->connection(new PostgreSQLPlatform(), [false, true], $calls);

        $this->assertTrue(NamedLock::acquire($connection, 'name', 2));
        $this->assertCount(2, $calls);
    }

    public function testSqlServerAndOracleHoldALockFileUntilItIsReleased(): void
    {
        foreach ([new SQLServerPlatform(), new OraclePlatform()] as $platform) {
            $calls = new ArrayObject();
            $connection = $this->connection($platform, [], $calls);
            $name = 'named-lock-test-'.bin2hex(random_bytes(8));

            $this->assertTrue(NamedLock::acquire($connection, $name));
            $this->assertFalse(NamedLock::acquire($connection, $name), 'Held until released.');
            NamedLock::release($connection, $name);
            $this->assertTrue(NamedLock::acquire($connection, $name));
            NamedLock::release($connection, $name);

            $this->assertSame([], $calls->getArrayCopy(), 'No SQL: neither has GET_LOCK().');
        }
    }

    public function testSqliteAlwaysGrantsTheLockAndAsksNothing(): void
    {
        $calls = new ArrayObject();
        $connection = $this->connection(new SqlitePlatform(), [], $calls);

        $this->assertTrue(NamedLock::acquire($connection, 'name', 5));
        NamedLock::release($connection, 'name');
        $this->assertSame([], $calls->getArrayCopy());
    }
}
