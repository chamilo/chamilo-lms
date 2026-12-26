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
use Doctrine\DBAL\Platforms\OraclePlatform;
use SensitiveParameter;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * Test-only. The fixtures of the suite write some SQL by hand, in MySQL's dialect (a UUID built with UNHEX(), a
 * column named "level" or "public", FOREIGN_KEY_CHECKS ...). Oracle (beta) runs them translated; any other database
 * is left alone. It sits in front of OracleMiddleware (a lower priority number wraps the outer layer).
 */
#[AsMiddleware(priority: 50)]
final class OracleFixtureCompatMiddleware implements Middleware
{
    /**
     * A version 4 UUID in its text form, from the 16 bytes Oracle generates: one character of the third group and one of
     * the fourth are replaced by the version (4) and a valid variant (a), which the uuid type checks.
     */
    private const TEXT_UUID = 'LOWER(REGEXP_REPLACE(RAWTOHEX(SYS_GUID()), \'([0-9A-F]{8})([0-9A-F]{4})[0-9A-F]([0-9A-F]{3})[0-9A-F]([0-9A-F]{3})([0-9A-F]{12})\', \'\1-\2-4\3-a\4-\5\'))';

    public function wrap(Driver $driver): Driver
    {
        if (!$driver->getDatabasePlatform() instanceof OraclePlatform) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare(OracleFixtureCompatMiddleware::translate($sql))) extends AbstractStatementMiddleware {
                            public function bindValue($param, $value, $type = ParameterType::STRING)
                            {
                                // The fixtures bind the 16 raw bytes of a uuid; the column of Oracle holds the text form.
                                return parent::bindValue($param, PostgreSqlFixtureCompatMiddleware::uuidText($value), $type);
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        return parent::query(OracleFixtureCompatMiddleware::translate($sql));
                    }

                    public function exec(string $sql): int
                    {
                        return parent::exec(OracleFixtureCompatMiddleware::translate($sql));
                    }
                };
            }
        };
    }

    public static function translate(string $sql): string
    {
        if (1 === preg_match('/\A\s*SET\s+FOREIGN_KEY_CHECKS\s*=\s*([01])\s*;?\s*\z/i', $sql, $m)) {
            // Oracle cannot switch its constraints off for the session without DDL, which would end the test
            // transaction. Deferring them does the same here, as the transaction of a test is never committed; it
            // needs a test schema whose foreign keys are DEFERRABLE, and changes nothing otherwise.
            return '0' === $m[1] ? 'SET CONSTRAINTS ALL DEFERRED' : 'SELECT 1 FROM DUAL';
        }

        // GET_LOCK()/RELEASE_LOCK(): a cross-suite lock that a single process does not need.
        $sql = (string) preg_replace('/\bSELECT\s+(?:GET_LOCK|RELEASE_LOCK)\([^()]*\)\s*(?:AS\s+\w+\s*)?\z/i', 'SELECT 1 FROM DUAL', $sql);

        // The uuid columns are CHAR(36) on Oracle (MySQL keeps 16 bytes): they hold the text form, which the type reads.
        $sql = (string) preg_replace_callback(
            "/UNHEX\\(\\s*REPLACE\\(\\s*UUID\\(\\)\\s*,\\s*'-'\\s*,\\s*''\\s*\\)\\s*\\)/i",
            static fn (): string => self::TEXT_UUID,
            $sql
        );
        $sql = (string) preg_replace('/\bNOW\(\)/i', 'SYSTIMESTAMP', $sql);
        $sql = (string) preg_replace('/\bDATABASE\(\)/i', "SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')", $sql);

        // NUMBER is a type name: it is not allowed as the alias of a column.
        $sql = (string) preg_replace('/\bAS\s+number\b(?!\s*[(,)])(?=\s+FROM\b)/i', 'AS "NUMBER"', $sql);

        // The columns that the fixtures name bare although they are reserved words on Oracle.
        $sql = self::quoteWord($sql, 'level');
        $sql = self::quoteWord($sql, 'public');
        $sql = self::quoteWord($sql, 'size');

        // MySQL stops at the last day of a shorter month (31 March minus one month is 28 February), as ADD_MONTHS() does.
        return (string) preg_replace_callback(
            "/\\bDATE\\(\\s*'(\\d{4}-\\d{2}-\\d{2})'\\s*-\\s*INTERVAL\\s+(\\d+)\\s+(DAY|MONTH|YEAR)S?\\s*\\)/i",
            static fn (array $m): string => match (strtoupper($m[3])) {
                'DAY' => "(TO_DATE('".$m[1]."', 'YYYY-MM-DD') - ".$m[2].')',
                'MONTH' => "ADD_MONTHS(TO_DATE('".$m[1]."', 'YYYY-MM-DD'), -".$m[2].')',
                default => "ADD_MONTHS(TO_DATE('".$m[1]."', 'YYYY-MM-DD'), -".(12 * (int) $m[2]).')',
            },
            $sql,
        );
    }

    /**
     * Quotes a bare word, outside the string literals, only where it names a column of an INSERT or follows a dot or
     * an alias in a statement of the tables that have such a column (resource_node).
     */
    private static function quoteWord(string $sql, string $word): string
    {
        if (false === stripos($sql, 'resource_node') && 1 !== preg_match('/\bINSERT\s+INTO\b/i', $sql)) {
            return $sql;
        }

        $parts = (array) preg_split("/('(?:[^'\\\\]|\\\\.|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if (0 === $i % 2) {
                $parts[$i] = (string) preg_replace('/(?<![\w"])'.$word.'(?![\w"(])/i', '"'.strtoupper($word).'"', (string) $part);
            }
        }

        return implode('', $parts);
    }
}
