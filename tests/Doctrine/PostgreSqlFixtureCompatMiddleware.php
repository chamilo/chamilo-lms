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
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use SensitiveParameter;
use Symfony\Component\Uid\Uuid;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * TEST ENVIRONMENT ONLY (registered in config/services_test.yaml). Many characterization tests build their
 * fixtures with raw MySQL statements. When the test suite runs against PostgreSQL (beta), this middleware translates
 * the few MySQL-only constructs those fixtures use, so that a failure on PostgreSQL points at a defect of the
 * application code rather than at the fixture. The production code never goes through it, and it does nothing on
 * MySQL/MariaDB (the driver is returned as it is).
 *
 * Translated: SET FOREIGN_KEY_CHECKS (fixtures create rows without their parents), UNHEX(REPLACE(UUID(), '-', ''))
 * (the binary uuid of a row), GET_LOCK()/RELEASE_LOCK() (a cross-suite lock that a single process does not need),
 * DATABASE() (the schema name read from information_schema) and backticked identifiers, and the binary uuid parameters.
 */
#[AsMiddleware(priority: 50)]
final class PostgreSqlFixtureCompatMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare(PostgreSqlFixtureCompatMiddleware::translate($sql))) extends AbstractStatementMiddleware {
                            public function bindValue($param, $value, $type = ParameterType::STRING)
                            {
                                return parent::bindValue($param, PostgreSqlFixtureCompatMiddleware::uuidText($value), $type);
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        return parent::query(PostgreSqlFixtureCompatMiddleware::translate($sql));
                    }

                    public function exec(string $sql): int
                    {
                        return parent::exec(PostgreSqlFixtureCompatMiddleware::translate($sql));
                    }
                };
            }
        };
    }

    /**
     * The fixtures bind the raw 16 bytes of a uuid (Uuid::v4()->toBinary()); a uuid column of PostgreSQL wants the text
     * form. A 16-byte string that is not valid UTF-8 could not be stored in any text column anyway.
     */
    public static function uuidText(mixed $value): mixed
    {
        if (\is_string($value) && 16 === \strlen($value) && !mb_check_encoding($value, 'UTF-8')) {
            $text = Uuid::fromBinary($value)->toRfc4122();
            if (Uuid::isValid($text)) {
                return $text;
            }

            // random_bytes(16) is not a valid uuid: the version (4) and the variant are set, which the uuid type checks.
            $value[6] = \chr((\ord($value[6]) & 0x0F) | 0x40);
            $value[8] = \chr((\ord($value[8]) & 0x3F) | 0x80);

            return Uuid::fromBinary($value)->toRfc4122();
        }

        return $value;
    }

    /**
     * c_survey_answer has a column named "user", a reserved word of PostgreSQL that the fixtures write bare
     * (INSERT column lists, SELECT user, WHERE user = ?): every bare word user outside a string literal is quoted,
     * which is also right for the table of the same name.
     */
    private static function quoteUser(string $sql): string
    {
        $parts = (array) preg_split("/('(?:[^'\\\\]|\\\\.|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if (0 === $i % 2) {
                $parts[$i] = (string) preg_replace('/(?<![\w".])user(?![\w"])/i', '"user"', (string) $part);
            }
        }

        return implode('', $parts);
    }

    public static function translate(string $sql): string
    {
        if (1 === preg_match('/\A\s*SET\s+FOREIGN_KEY_CHECKS\s*=\s*([01])\s*;?\s*\z/i', $sql, $m)) {
            return '0' === $m[1] ? 'SET session_replication_role = replica' : 'SET session_replication_role = DEFAULT';
        }
        $sql = (string) preg_replace("/UNHEX\\(\\s*REPLACE\\(\\s*UUID\\(\\)\\s*,\\s*'-'\\s*,\\s*''\\s*\\)\\s*\\)/i", 'gen_random_uuid()', $sql);
        $sql = (string) preg_replace('/\b(?:GET_LOCK|RELEASE_LOCK)\([^()]*\)/i', '1', $sql);
        $sql = (string) preg_replace('/\bDATABASE\(\)/i', 'current_schema()', $sql);

        if (false !== stripos($sql, 'c_survey_answer')) {
            $sql = self::quoteUser($sql);
        }

        return (string) preg_replace('/`(\w+)`/', '"$1"', $sql);
    }
}
