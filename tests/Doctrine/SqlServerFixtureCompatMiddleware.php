<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use SensitiveParameter;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * TEST ENVIRONMENT ONLY (registered in config/services_test.yaml). Many characterization tests build their
 * fixtures with raw MySQL statements. When the test suite runs against SQL Server (beta), this middleware translates
 * the MySQL-only constructs those fixtures use, so that a failure on SQL Server points at a defect of the application
 * code and not at the fixture. The production code never goes through it, and it does nothing on the other platforms
 * (the driver is returned as it is). The backticks, LIMIT and the table "user" are the business of the production
 * rewriter (SqlServerSqlRewriter), which this middleware runs in front of.
 *
 * Translated: the bare columns public and user (c_survey_answer), SET FOREIGN_KEY_CHECKS (fixtures create rows without their parents), UNHEX(REPLACE(UUID(), '-', '')) (the
 * uuid of a row: a uniqueidentifier on SQL Server), GET_LOCK()/RELEASE_LOCK() (a cross-suite lock that a single process
 * does not need), DATABASE() (the schema or the database name), NOW(), DATE_ADD()/DATE_SUB() with an INTERVAL, and the
 * uuid parameters bound as 16 raw bytes.
 */
#[AsMiddleware(priority: 50)]
final class SqlServerFixtureCompatMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver->getDatabasePlatform() instanceof SQLServerPlatform) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare(SqlServerFixtureCompatMiddleware::translate($sql))) extends AbstractStatementMiddleware {
                            public function bindValue($param, $value, $type = ParameterType::STRING)
                            {
                                return parent::bindValue($param, PostgreSqlFixtureCompatMiddleware::uuidText($value), $type);
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        return parent::query(SqlServerFixtureCompatMiddleware::translate($sql));
                    }

                    public function exec(string $sql): int
                    {
                        return parent::exec(SqlServerFixtureCompatMiddleware::translate($sql));
                    }
                };
            }
        };
    }

    /**
     * resource_node has a column named "public" and c_survey_answer one named "user", reserved words of SQL Server that
     * the fixtures write bare (even after a dot). A bare user is worse than an error: it is the USER function, so
     * "WHERE user = ?" is quietly false. Every bare word outside a string literal is quoted.
     */
    private static function quoteWord(string $sql, string $word): string
    {
        $parts = (array) preg_split("/('(?:[^'\\\\]|\\\\.|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if (0 === $i % 2) {
                $parts[$i] = (string) preg_replace('/(?<![\w\[])'.$word.'(?![\w\]])/i', '['.$word.']', (string) $part);
            }
        }

        return implode('', $parts);
    }

    public static function translate(string $sql): string
    {
        if (1 === preg_match('/\A\s*SET\s+FOREIGN_KEY_CHECKS\s*=\s*([01])\s*;?\s*\z/i', $sql, $m)) {
            // Re-enabling does not check the rows again (that would be WITH CHECK): the fixtures are not consistent.
            return '0' === $m[1]
                ? "EXEC sp_MSforeachtable 'ALTER TABLE ? NOCHECK CONSTRAINT ALL'"
                : "EXEC sp_MSforeachtable 'ALTER TABLE ? CHECK CONSTRAINT ALL'";
        }

        $sql = (string) preg_replace("/UNHEX\\(\\s*REPLACE\\(\\s*UUID\\(\\)\\s*,\\s*'-'\\s*,\\s*''\\s*\\)\\s*\\)/i", 'NEWID()', $sql);
        $sql = (string) preg_replace('/\b(?:GET_LOCK|RELEASE_LOCK)\([^()]*\)/i', '1', $sql);
        // information_schema.table_schema is the schema (dbo), the database is table_catalog.
        $sql = (string) preg_replace('/\btable_schema(\s*=\s*)DATABASE\(\)/i', 'table_schema$1SCHEMA_NAME()', $sql);
        $sql = (string) preg_replace('/\bDATABASE\(\)/i', 'DB_NAME()', $sql);
        $sql = (string) preg_replace('/\bNOW\(\)/i', 'GETDATE()', $sql);

        $sql = self::quoteWord($sql, 'public');
        if (false !== stripos($sql, 'c_survey_answer')) {
            $sql = self::quoteWord($sql, 'user');
        }

        $sql = (string) preg_replace_callback(
            '/\bDATE_(ADD|SUB)\(\s*([^,()]+(?:\([^()]*\))?)\s*,\s*INTERVAL\s+(-?\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)S?\s*\)/i',
            static fn (array $m): string => 'DATEADD('.strtolower($m[4]).', '.('SUB' === strtoupper($m[1]) ? '-' : '').$m[3].', '.trim($m[2]).')',
            $sql,
        );

        return self::allowExplicitIdentity($sql);
    }

    /**
     * The fixtures give the id of the rows they insert, which SQL Server refuses for an IDENTITY column unless the
     * table is switched for it. Only for the statement itself (and whatever happens to it), and only when the table
     * has an identity column.
     */
    private static function allowExplicitIdentity(string $sql): string
    {
        if (1 !== preg_match('/\A\s*INSERT\s+INTO\s+([\[\]"`\w.]+)\s*\(([^)]*)\)/i', $sql, $m)
            || 1 !== preg_match('/(?<![\w])\[?(?:id|iid)\]?(?![\w])/i', $m[2])) {
            return $sql;
        }

        $table = $m[1];
        $name = str_replace("'", "''", trim($table, '[]"`'));
        $has = "OBJECTPROPERTY(OBJECT_ID(N'".$name."'), 'TableHasIdentity') = 1";
        $statement = rtrim(trim($sql), ';');

        return 'IF '.$has.' SET IDENTITY_INSERT '.$table.' ON; '
            .'BEGIN TRY '.$statement.'; END TRY '
            .'BEGIN CATCH IF '.$has.' SET IDENTITY_INSERT '.$table.' OFF; THROW; END CATCH; '
            .'IF '.$has.' SET IDENTITY_INSERT '.$table.' OFF;';
    }
}
