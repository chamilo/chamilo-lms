<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

/**
 * PostgreSQL (beta) only: quotes the reserved table name "user" in the raw SQL of the legacy code
 * (see ReservedTableSqlRewriter), as the innermost middleware so that it still sees the PostgreSQL driver. Every other driver is returned as it is, so MySQL/MariaDB and SQLite
 * run exactly the SQL they were given.
 */
#[AsMiddleware(priority: 100)]
final class PostgreSqlReservedTableMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractPostgreSQLDriver) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return parent::prepare(ReservedTableSqlRewriter::rewrite($sql));
                    }

                    public function query(string $sql): Result
                    {
                        return parent::query(ReservedTableSqlRewriter::rewrite($sql));
                    }

                    public function exec(string $sql): int
                    {
                        return parent::exec(ReservedTableSqlRewriter::rewrite($sql));
                    }
                };
            }
        };
    }
}
