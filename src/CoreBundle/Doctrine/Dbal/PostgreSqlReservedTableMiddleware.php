<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Type\CitextType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use SensitiveParameter;

/**
 * PostgreSQL (beta) only: quotes the reserved table name "user" in the raw SQL of the legacy code
 * (see ReservedTableSqlRewriter), turns LIKE into ILIKE (the MySQL collation is case-insensitive) and makes the platform write boolean literals as 1/0, as the innermost middleware so that it still sees the PostgreSQL driver. Every other driver is returned as it is, so MySQL/MariaDB and SQLite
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
            public function getDatabasePlatform()
            {
                return self::numericBooleans(parent::getDatabasePlatform());
            }

            public function createDatabasePlatformForVersion($version)
            {
                return self::numericBooleans(parent::createDatabasePlatformForVersion($version));
            }

            /**
             * The boolean columns are 0/1 SMALLINTs here (PostgreSqlBooleanType): a DQL "= true" must be "= 1".
             */
            private static function numericBooleans(AbstractPlatform $platform): AbstractPlatform
            {
                if ($platform instanceof PostgreSQLPlatform) {
                    $platform->setUseBooleanTrueFalseStrings(false);
                    // So that the schema tool recognises the CITEXT columns and sees no difference with the entities.
                    CitextType::register();
                    $platform->registerDoctrineTypeMapping('citext', CitextType::NAME);
                }

                return $platform;
            }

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
