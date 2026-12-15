<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractOracleDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use SensitiveParameter;

/**
 * Oracle (beta) only: sets the session up like MySQL's (ISO date formats, "." as decimal separator, comparisons and
 * LIKE that ignore the case and the accents like utf8mb4_unicode_ci) and rewrites the raw SQL of the legacy code,
 * written for MySQL/MariaDB (see SqlServerSqlRewriter), and gives DBAL a platform with Oracle 12.2's identifier length
 * (Oracle12cPlatform). Every other driver is returned as it is.
 */
#[AsMiddleware(priority: 100)]
final class OracleMiddleware implements Middleware
{
    public const SESSION_SQL = "ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
        ." NLS_TIME_FORMAT = 'HH24:MI:SS'"
        ." NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
        ." NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS TZH:TZM'"
        ." NLS_NUMERIC_CHARACTERS = '.,'"
        .' NLS_COMP = LINGUISTIC NLS_SORT = BINARY_AI';

    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractOracleDriver) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function getDatabasePlatform(): AbstractPlatform
            {
                return new Oracle12cPlatform();
            }

            /**
             * DBAL asks for the platform of the server version it found when it connects.
             *
             * @param mixed $version
             */
            public function createDatabasePlatformForVersion($version): AbstractPlatform
            {
                return new Oracle12cPlatform();
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec(OracleMiddleware::SESSION_SQL);

                return new class($connection) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        [$rewritten, $swaps] = SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql);
                        $statement = parent::prepare($rewritten);

                        return [] === $swaps ? $statement : new SqlServerSwappedStatement($statement, $swaps);
                    }

                    public function query(string $sql): Result
                    {
                        return parent::query(SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0]);
                    }

                    public function exec(string $sql): int
                    {
                        return parent::exec(SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0]);
                    }
                };
            }
        };
    }
}
