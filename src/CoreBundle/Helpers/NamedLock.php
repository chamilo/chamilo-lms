<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * An advisory lock held by the database session under a name, per database platform: GET_LOCK()/RELEASE_LOCK() on
 * MySQL/MariaDB, pg_try_advisory_lock()/pg_advisory_unlock() on PostgreSQL. SQLite has a single writer and no such
 * function, so the lock is always granted there. SQL Server and Oracle (beta) use a lock file of this server, which
 * does not reach the other servers of a platform that has several.
 *
 * Like GET_LOCK(), the lock belongs to the connection that took it and must be released on that connection.
 */
#[Exclude]
final class NamedLock
{
    private const POLL_MICROSECONDS = 100000;

    /**
     * @var array<string, LockInterface> the lock files held by this process, by name
     */
    private static array $fileLocks = [];

    /**
     * @param int $timeoutSeconds how long to wait for the lock (0: do not wait)
     */
    public static function acquire(Connection $connection, string $name, int $timeoutSeconds = 0): bool
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof MySQLPlatform) {
            return 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, ?)', [$name, $timeoutSeconds]);
        }
        if (!$platform instanceof PostgreSQLPlatform && !self::usesLockFile($platform)) {
            return true;
        }

        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            if (self::tryAcquire($connection, $name)) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }

    public static function release(Connection $connection, string $name): void
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof MySQLPlatform) {
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $connection->fetchOne('SELECT pg_advisory_unlock(hashtext(?))', [$name]);
        } elseif (isset(self::$fileLocks[$name])) {
            self::$fileLocks[$name]->release();
            unset(self::$fileLocks[$name]);
        }
    }

    private static function usesLockFile(AbstractPlatform $platform): bool
    {
        return $platform instanceof SQLServerPlatform || $platform instanceof OraclePlatform;
    }

    private static function tryAcquire(Connection $connection, string $name): bool
    {
        if (!self::usesLockFile($connection->getDatabasePlatform())) {
            return true === filter_var($connection->fetchOne('SELECT pg_try_advisory_lock(hashtext(?))', [$name]), FILTER_VALIDATE_BOOLEAN);
        }

        if (isset(self::$fileLocks[$name])) {
            return false;
        }
        // The database of the connection keeps the platforms that share a server apart.
        $lock = (new LockFactory(new FlockStore()))->createLock(hash('sha256', serialize($connection->getParams()).$name), null);
        if (!$lock->acquire()) {
            return false;
        }
        self::$fileLocks[$name] = $lock;

        return true;
    }
}
