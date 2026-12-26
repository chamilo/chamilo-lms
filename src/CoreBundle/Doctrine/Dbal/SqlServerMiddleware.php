<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractSQLServerDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use SensitiveParameter;

/**
 * SQL Server (beta) only: rewrites the raw SQL of the legacy code, written for MySQL/MariaDB, so that SQL Server
 * accepts it (see SqlServerSqlRewriter), and gives DBAL the platform that creates the cascade triggers
 * (SqlServerCascadePlatform). Every other driver is returned as it is, so MySQL/MariaDB, PostgreSQL and
 * SQLite run exactly the SQL they were given.
 */
#[AsMiddleware(priority: 100)]
final class SqlServerMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractSQLServerDriver) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function getDatabasePlatform(): AbstractPlatform
            {
                return new SqlServerCascadePlatform();
            }

            /**
             * DBAL asks for the platform of the server version it found when it connects.
             *
             * @param mixed $version
             */
            public function createDatabasePlatformForVersion($version): AbstractPlatform
            {
                return new SqlServerCascadePlatform();
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                // pdo_sqlsrv returns every number as a string unless asked otherwise, and the legacy code (typed
                // arguments, === comparisons) expects the integers and floats MySQL and PostgreSQL return.
                if (\defined('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')) {
                    $params['driverOptions'][\constant('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')] = true;
                }

                // A server that signs its own certificate (the default of the container images) is refused by
                // ODBC Driver 18 unless it is told to trust it. A DATABASE_URL cannot carry a driver option, so
                // the installer writes ?trustServerCertificate=1 and the option is set here, as a DSN option
                // (a string key: DBAL puts those in the connection string).
                /** @var array<string, mixed> $urlOptions the parameters DBAL did not know, kept by its URL parser */
                $urlOptions = $params;
                if (!empty($urlOptions['trustServerCertificate'])) {
                    $params['driverOptions']['TrustServerCertificate'] = 'yes';
                }

                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        [$rewritten, $swaps] = SqlServerSqlRewriter::rewriteWithSwaps($sql);
                        [$rewritten, $names] = SqlServerSqlRewriter::expandRepeatedNamedParameters($rewritten);
                        $statement = parent::prepare($rewritten);
                        if ([] !== $names) {
                            return new SqlServerNamedParametersStatement($statement, $names);
                        }

                        return new SqlServerSwappedStatement($statement, $swaps);
                    }

                    public function query(string $sql): Result
                    {
                        return new BufferedRowCountResult(parent::query(SqlServerSqlRewriter::rewrite($sql)));
                    }

                    public function exec(string $sql): int
                    {
                        return parent::exec(SqlServerSqlRewriter::rewrite($sql));
                    }
                };
            }
        };
    }
}
