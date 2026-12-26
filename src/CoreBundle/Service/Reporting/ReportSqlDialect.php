<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

use const PREG_SPLIT_DELIM_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;
use const SORT_FLAG_CASE;
use const SORT_STRING;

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

        if ($this->platform instanceof SQLServerPlatform) {
            return $this->sqlServerDateFormat($column, $format);
        }
        if ($this->platform instanceof OraclePlatform) {
            if ('%w' === $format) {
                // TO_CHAR(.., 'D') depends on the territory of the session: the Julian day number does not.
                return "TO_CHAR(MOD(TO_NUMBER(TO_CHAR($column, 'J')) + 1, 7))";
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
        if ($this->platform instanceof SQLServerPlatform) {
            return "DATEDIFF_BIG(SECOND, $fromColumn, $toColumn)";
        }
        if ($this->platform instanceof OraclePlatform) {
            // DATE minus DATE is a number of days: the cast drops the fraction of a second of a TIMESTAMP.
            return "ROUND((CAST($toColumn AS DATE) - CAST($fromColumn AS DATE)) * 86400)";
        }

        throw $this->unsupported();
    }

    /**
     * $expression limited to the range [$min, $max] (both integers).
     */
    public function clamp(string $expression, int $min, int $max): string
    {
        if ($this->platform instanceof MySQLPlatform || $this->platform instanceof PostgreSQLPlatform || $this->platform instanceof OraclePlatform) {
            return "LEAST(GREATEST($expression, $min), $max)";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "MIN(MAX($expression, $min), $max)";
        }
        if ($this->platform instanceof SQLServerPlatform) {
            // Not a (SELECT MIN(v) FROM (VALUES ...)): the callers sum this expression and SQL Server refuses an
            // aggregate over a subquery. A NULL stays NULL, like LEAST(GREATEST(NULL, ...), ...).
            return "CASE WHEN $expression < $min THEN $min WHEN $expression > $max THEN $max ELSE $expression END";
        }

        throw $this->unsupported();
    }

    /**
     * The larger of two values, NULL as soon as one of them is NULL (MySQL's GREATEST(a, b)). PostgreSQL's GREATEST()
     * ignores NULLs, so it is guarded; SQLite's scalar MAX(a, b) already returns NULL for a NULL argument.
     */
    public function greatest(string $first, string $second): string
    {
        $this->assertColumn($first);
        $this->assertColumn($second);

        if ($this->platform instanceof MySQLPlatform || $this->platform instanceof OraclePlatform) {
            return "GREATEST($first, $second)";
        }
        if ($this->platform instanceof PostgreSQLPlatform) {
            return "CASE WHEN $first IS NULL OR $second IS NULL THEN NULL ELSE GREATEST($first, $second) END";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "MAX($first, $second)";
        }
        if ($this->platform instanceof SQLServerPlatform) {
            return "CASE WHEN $first IS NULL OR $second IS NULL THEN NULL WHEN $first >= $second THEN $first ELSE $second END";
        }

        throw $this->unsupported();
    }

    /**
     * The two columns joined by a space, a NULL one skipped (MySQL's CONCAT_WS(' ', a, b)): "First Last", "Last" or "First".
     */
    public function concatWords(string $first, string $second): string
    {
        $this->assertColumn($first);
        $this->assertColumn($second);

        if ($this->platform instanceof MySQLPlatform || $this->platform instanceof PostgreSQLPlatform) {
            return "CONCAT_WS(' ', $first, $second)";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "TRIM(COALESCE($first, '') || ' ' || COALESCE($second, ''))";
        }
        if ($this->platform instanceof SQLServerPlatform) {
            return "LTRIM(RTRIM(COALESCE($first, '') + ' ' + COALESCE($second, '')))";
        }
        if ($this->platform instanceof OraclePlatform) {
            return "TRIM(COALESCE($first, '') || ' ' || COALESCE($second, ''))";
        }

        throw $this->unsupported();
    }

    /**
     * A UNIX timestamp column as a "Y-m-d H:i:s" date time, in the time zone of the database session for MySQL and
     * PostgreSQL (like MySQL's FROM_UNIXTIME()) and in UTC for SQLite.
     */
    public function fromUnixTime(string $column): string
    {
        $this->assertColumn($column);

        if ($this->platform instanceof MySQLPlatform) {
            return "FROM_UNIXTIME($column)";
        }
        if ($this->platform instanceof PostgreSQLPlatform) {
            return "CAST(TO_TIMESTAMP($column) AS TIMESTAMP)";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "DATETIME($column, 'unixepoch')";
        }
        if ($this->platform instanceof SQLServerPlatform) {
            return "DATEADD(SECOND, $column, CAST('1970-01-01' AS DATETIME2(0)))";
        }
        if ($this->platform instanceof OraclePlatform) {
            return "(DATE '1970-01-01' + $column / 86400)";
        }

        throw $this->unsupported();
    }

    /**
     * The distinct values of a column in ascending order, joined by ", " (MySQL's GROUP_CONCAT(DISTINCT x ORDER BY x
     * SEPARATOR ', ')); an aggregate expression. SQL Server's STRING_AGG() has no DISTINCT, so the values it returns
     * are only complete once the result went through distinctList().
     */
    public function groupConcatDistinct(string $column): string
    {
        $this->assertColumn($column);

        if ($this->platform instanceof MySQLPlatform) {
            return "GROUP_CONCAT(DISTINCT $column ORDER BY $column SEPARATOR ', ')";
        }
        if ($this->platform instanceof PostgreSQLPlatform) {
            return "STRING_AGG(DISTINCT CAST($column AS TEXT), ', ' ORDER BY CAST($column AS TEXT))";
        }
        if ($this->platform instanceof SqlitePlatform) {
            return "GROUP_CONCAT(DISTINCT $column)";
        }
        if ($this->platform instanceof OraclePlatform) {
            return "LISTAGG(DISTINCT $column, ', ') WITHIN GROUP (ORDER BY $column)";
        }
        if ($this->platform instanceof SQLServerPlatform) {
            // A separator that no title holds, so that distinctList() can tell the values apart.
            return "STRING_AGG(CAST($column AS NVARCHAR(MAX)), CHAR(31))";
        }

        throw $this->unsupported();
    }

    /**
     * A long text column as a value that can be grouped and compared: Oracle refuses both on a CLOB.
     */
    public function comparableText(string $column): string
    {
        $this->assertColumn($column);

        return $this->platform instanceof OraclePlatform ? "DBMS_LOB.SUBSTR($column, 1000, 1)" : $column;
    }

    /**
     * The list a groupConcatDistinct() column is meant to hold. Only SQL Server needs work: the other database
     * platforms already return it.
     */
    public function distinctList(?string $value): ?string
    {
        if (null === $value || !$this->platform instanceof SQLServerPlatform) {
            return $value;
        }
        $values = array_unique(explode("\x1F", $value));
        sort($values, SORT_STRING | SORT_FLAG_CASE);

        return implode(', ', $values);
    }

    /**
     * FORMAT() is slow and culture dependent: the supported tokens are built from DATEPART() and padded instead.
     */
    private function sqlServerDateFormat(string $column, string $format): string
    {
        if ('%w' === $format) {
            return "CAST(DATEPART(WEEKDAY, $column) - 1 AS NVARCHAR(1))";
        }
        if (str_contains($format, '%w')) {
            throw new InvalidArgumentException('The weekday token cannot be combined with other tokens.');
        }

        $parts = [];
        foreach (preg_split('~(%[YmdH])~', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $parts[] = match ($piece) {
                '%Y' => "CAST(DATEPART(YEAR, $column) AS NVARCHAR(4))",
                '%m' => "RIGHT('0' + CAST(DATEPART(MONTH, $column) AS NVARCHAR(2)), 2)",
                '%d' => "RIGHT('0' + CAST(DATEPART(DAY, $column) AS NVARCHAR(2)), 2)",
                '%H' => "RIGHT('0' + CAST(DATEPART(HOUR, $column) AS NVARCHAR(2)), 2)",
                default => "'".$piece."'",
            };
        }

        return '('.implode(' + ', $parts).')';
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
