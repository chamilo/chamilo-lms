<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * An advisory lock held by the database session under a name, per database platform: GET_LOCK()/RELEASE_LOCK() on
 * MySQL/MariaDB, pg_try_advisory_lock()/pg_advisory_unlock() on PostgreSQL. SQLite has a single writer and no such
 * function, so the lock is always granted there.
 *
 * Like GET_LOCK(), the lock belongs to the connection that took it and must be released on that connection.
 */
#[Exclude]
final class NamedLock
{
    private const POLL_MICROSECONDS = 100000;

    /**
     * @param int $timeoutSeconds how long to wait for the lock (0: do not wait)
     */
    public static function acquire(Connection $connection, string $name, int $timeoutSeconds = 0): bool
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof MySQLPlatform) {
            return 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, ?)', [$name, $timeoutSeconds]);
        }
        if (!$platform instanceof PostgreSQLPlatform) {
            return true;
        }

        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            if (true === filter_var($connection->fetchOne('SELECT pg_try_advisory_lock(hashtext(?))', [$name]), FILTER_VALIDATE_BOOLEAN)) {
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
        }
    }
}
