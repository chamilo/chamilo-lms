<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Driver\Exception as DriverException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * A plain PDO connection to the test database, for the DDL of plugin tables that cannot run inside a test (it breaks
 * the DAMA savepoint). Same database as Doctrine, which adds the dbname_suffix of the test environment (doctrine.yaml):
 * "_test" unless DATABASE_TEST_SUFFIX overrides it, the way a local setup with a differently named test database must
 * do for Doctrine too.
 *
 * DAMA keeps the transaction of the last test open until the next class starts, so its locks would block this DDL
 * in tearDownAfterClass() forever: it is rolled back first, as DAMA would do anyway.
 */
final class PluginTestDatabase
{
    /**
     * The plugins create their tables with MySQL DDL, through a MySQL connection of their own (see the class comment):
     * on another database system (SQL Server, Oracle, PostgreSQL, SQLite) these tests cannot run, and plugins are not
     * supported there yet. Call it first in a setUpBeforeClass() or in a helper that opens the MySQL connection.
     */
    public static function skipUnlessMySql(): void
    {
        if (!self::isMySql()) {
            TestCase::markTestSkipped('The plugins install their tables with MySQL DDL: not supported on this database system yet.');
        }
    }

    public static function isMySql(): bool
    {
        $url = (string) ($_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '');

        return '' === $url || 1 === preg_match('~^(?:pdo-)?(?:mysql|mariadb)~i', $url);
    }

    public static function pdo(): PDO
    {
        self::skipUnlessMySql();

        // Releases the metadata locks of the test transaction before the DDL, then opens a new one for the
        // PHPUnit extension to roll back. Outside a test there is no transaction to release.
        try {
            StaticDriver::rollBack();
            StaticDriver::beginTransaction();
        } catch (DriverException) {
        }

        $dsn = \sprintf(
            'mysql:host=%s;port=%s;dbname=%s',
            $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
            $_SERVER['DATABASE_PORT'] ?? '3306',
            ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? '')
        );

        return new PDO($dsn, $_SERVER['DATABASE_USER'] ?? 'root', $_SERVER['DATABASE_PASSWORD'] ?? '');
    }
}
