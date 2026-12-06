<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * SQL expression builder for the few date computations the reports cannot express in a platform-neutral way.
 *
 * Only fixed, developer-controlled column names may be passed (a plain or qualified identifier, or a
 * COALESCE of two of them): the result is meant to be spliced into a DBAL QueryBuilder expression.
 * MySQL/MariaDB are executed in production; PostgreSQL and SQLite are provided as expression strings.
 * Not a service: it is built from a connection (fromConnection()) or a platform.
 */
#[Exclude]
final readonly class ReportSqlDialect
{
    private const IDENTIFIER = '[a-zA-Z_][a-zA-Z0-9_.]*';

    private const FORMAT = '~\A(?:%[YmdHw]|[-: /])+\z~D';

    public function __construct(
        private AbstractPlatform $platform,
    ) {}

    public static function fromConnection(Connection $connection): self
    {
        return new self($connection->getDatabasePlatform());
    }

    /**
     * Formats a date column. Supported format tokens: %Y %m %d %H %w (0 = Sunday), separators "-", ":", " " and "/".
     */
    public function dateFormat(string $column, string $format): string
    {
        $this->assertColumn($column);
        if (1 !== preg_match(self::FORMAT, $format)) {
            throw new InvalidArgumentException('Unsupported date format.');
        }

        if ($this->platform instanceof MySQLPlatform) {
            return "DATE_FORMAT($column, '$format')";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "strftime('$format', $column)";
        }
        if ($this->platform instanceof PostgreSQLPlatform) {
            if ('%w' === $format) {
                return "CAST(EXTRACT(DOW FROM $column) AS TEXT)";
            }
            if (str_contains($format, '%w')) {
                throw new InvalidArgumentException('The weekday token cannot be combined with other tokens.');
            }
            $pattern = strtr($format, ['%Y' => 'YYYY', '%m' => 'MM', '%d' => 'DD', '%H' => 'HH24']);

            return "TO_CHAR($column, '$pattern')";
        }

        throw $this->unsupported();
    }

    /**
     * Whole seconds from $from to $to (negative when $to is earlier), like MySQL's TIMESTAMPDIFF(SECOND, ...).
     */
    public function secondsBetween(string $fromColumn, string $toColumn): string
    {
        $this->assertColumn($fromColumn);
        $this->assertColumn($toColumn);

        if ($this->platform instanceof MySQLPlatform) {
            return "TIMESTAMPDIFF(SECOND, $fromColumn, $toColumn)";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "(CAST(strftime('%s', $toColumn) AS INTEGER) - CAST(strftime('%s', $fromColumn) AS INTEGER))";
        }
        if ($this->platform instanceof PostgreSQLPlatform) {
            return "CAST(TRUNC(EXTRACT(EPOCH FROM ($toColumn - $fromColumn))) AS BIGINT)";
        }

        throw $this->unsupported();
    }

    /**
     * $expression limited to the range [$min, $max] (both integers).
     */
    public function clamp(string $expression, int $min, int $max): string
    {
        if ($this->platform instanceof MySQLPlatform || $this->platform instanceof PostgreSQLPlatform) {
            return "LEAST(GREATEST($expression, $min), $max)";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "MIN(MAX($expression, $min), $max)";
        }

        throw $this->unsupported();
    }

    private function assertColumn(string $column): void
    {
        $identifier = self::IDENTIFIER;
        if (1 !== preg_match('~\A(?:'.$identifier.'|COALESCE\('.$identifier.',\s*'.$identifier.'\))\z~D', $column)) {
            throw new InvalidArgumentException('Unexpected SQL column expression.');
        }
    }

    private function unsupported(): LogicException
    {
        return new LogicException('Unsupported database platform: '.$this->platform::class);
    }
}
