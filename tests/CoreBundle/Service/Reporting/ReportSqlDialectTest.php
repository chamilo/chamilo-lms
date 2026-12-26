<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use Doctrine\DBAL\Platforms\DB2Platform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

class ReportSqlDialectTest extends TestCase
{
    public function testMySqlAndMariaDbExpressions(): void
    {
        foreach ([new MySQLPlatform(), new MariaDBPlatform()] as $platform) {
            $d = new ReportSqlDialect($platform);
            $this->assertSame("DATE_FORMAT(login_date, '%Y-%m')", $d->dateFormat('login_date', '%Y-%m'));
            $this->assertSame("DATE_FORMAT(l.login_date, '%w')", $d->dateFormat('l.login_date', '%w'));
            $this->assertSame('TIMESTAMPDIFF(SECOND, l.login_date, l.logout_date)', $d->secondsBetween('l.login_date', 'l.logout_date'));
            $this->assertSame('LEAST(GREATEST(x, 0), 60)', $d->clamp('x', 0, 60));
        }
    }

    public function testPostgreSqlExpressions(): void
    {
        $d = new ReportSqlDialect(new PostgreSQLPlatform());
        $this->assertSame("TO_CHAR(login_date, 'YYYY-MM')", $d->dateFormat('login_date', '%Y-%m'));
        $this->assertSame("TO_CHAR(login_date, 'YYYY-MM-DD')", $d->dateFormat('login_date', '%Y-%m-%d'));
        $this->assertSame("TO_CHAR(login_date, 'HH24')", $d->dateFormat('login_date', '%H'));
        $this->assertSame('CAST(EXTRACT(DOW FROM login_date) AS TEXT)', $d->dateFormat('login_date', '%w'));
        $this->assertSame(
            'CAST(TRUNC(EXTRACT(EPOCH FROM (logout_date - login_date))) AS BIGINT)',
            $d->secondsBetween('login_date', 'logout_date')
        );
        $this->assertSame('LEAST(GREATEST(x, 0), 60)', $d->clamp('x', 0, 60));
    }

    public function testSqliteExpressions(): void
    {
        $d = new ReportSqlDialect(new SqlitePlatform());
        $this->assertSame("strftime('%Y-%m', login_date)", $d->dateFormat('login_date', '%Y-%m'));
        $this->assertSame(
            "(CAST(strftime('%s', logout_date) AS INTEGER) - CAST(strftime('%s', login_date) AS INTEGER))",
            $d->secondsBetween('login_date', 'logout_date')
        );
        $this->assertSame('MIN(MAX(x, 0), 60)', $d->clamp('x', 0, 60));
    }

    /**
     * MySQL's GREATEST(a, b) is NULL when one argument is NULL; PostgreSQL's ignores NULLs, so it is guarded to give
     * the same answer, and SQLite's scalar MAX(a, b) is already NULL for a NULL argument.
     */
    public function testGreatestKeepsTheMySqlNullSemanticsOnEveryPlatform(): void
    {
        $this->assertSame(
            'GREATEST(COALESCE(a.x, a.y), b.z)',
            (new ReportSqlDialect(new MySQLPlatform()))->greatest('COALESCE(a.x, a.y)', 'b.z')
        );
        $this->assertSame(
            'CASE WHEN a.x IS NULL OR b.z IS NULL THEN NULL ELSE GREATEST(a.x, b.z) END',
            (new ReportSqlDialect(new PostgreSQLPlatform()))->greatest('a.x', 'b.z')
        );
        $this->assertSame('MAX(a.x, b.z)', (new ReportSqlDialect(new SqlitePlatform()))->greatest('a.x', 'b.z'));
    }

    public function testGreatestRejectsAnUnexpectedExpression(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ReportSqlDialect(new MySQLPlatform()))->greatest('a.x', '1); DROP TABLE x; --');
    }

    public function testNameJoinUnixTimeAndGroupConcatExpressions(): void
    {
        $mysql = new ReportSqlDialect(new MySQLPlatform());
        $this->assertSame("CONCAT_WS(' ', user.firstname, user.lastname)", $mysql->concatWords('user.firstname', 'user.lastname'));
        $this->assertSame('FROM_UNIXTIME(item_view.start_time)', $mysql->fromUnixTime('item_view.start_time'));
        $this->assertSame("GROUP_CONCAT(DISTINCT course.title ORDER BY course.title SEPARATOR ', ')", $mysql->groupConcatDistinct('course.title'));

        $pg = new ReportSqlDialect(new PostgreSQLPlatform());
        $this->assertSame("CONCAT_WS(' ', a, b)", $pg->concatWords('a', 'b'));
        $this->assertSame('CAST(TO_TIMESTAMP(t) AS TIMESTAMP)', $pg->fromUnixTime('t'));
        $this->assertSame("STRING_AGG(DISTINCT CAST(x AS TEXT), ', ' ORDER BY CAST(x AS TEXT))", $pg->groupConcatDistinct('x'));

        $sqlite = new ReportSqlDialect(new SqlitePlatform());
        $this->assertSame("TRIM(COALESCE(a, '') || ' ' || COALESCE(b, ''))", $sqlite->concatWords('a', 'b'));
        $this->assertSame("DATETIME(t, 'unixepoch')", $sqlite->fromUnixTime('t'));
        $this->assertSame('GROUP_CONCAT(DISTINCT x)', $sqlite->groupConcatDistinct('x'));

        $unknown = new ReportSqlDialect(new DB2Platform());
        foreach ([fn () => $unknown->concatWords('a', 'b'), fn () => $unknown->fromUnixTime('t'), fn () => $unknown->groupConcatDistinct('x')] as $call) {
            try {
                $call();
                $this->fail('An unsupported platform must be rejected.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $mysql->fromUnixTime('t); DROP TABLE user; --');
    }

    public function testSqlServerExpressions(): void
    {
        $d = new ReportSqlDialect(new SQLServerPlatform());
        $this->assertSame(
            "(CAST(DATEPART(YEAR, login_date) AS NVARCHAR(4)) + '-' + RIGHT('0' + CAST(DATEPART(MONTH, login_date) AS NVARCHAR(2)), 2))",
            $d->dateFormat('login_date', '%Y-%m')
        );
        $this->assertSame('CAST(DATEPART(WEEKDAY, login_date) - 1 AS NVARCHAR(1))', $d->dateFormat('login_date', '%w'));
        $this->assertSame('DATEDIFF_BIG(SECOND, a, b)', $d->secondsBetween('a', 'b'));
        $this->assertSame("LTRIM(RTRIM(COALESCE(a, '') + ' ' + COALESCE(b, '')))", $d->concatWords('a', 'b'));
        $this->assertSame("DATEADD(SECOND, t, CAST('1970-01-01' AS DATETIME2(0)))", $d->fromUnixTime('t'));
        $this->assertSame(
            'CASE WHEN x < 0 THEN 0 WHEN x > 60 THEN 60 ELSE x END',
            $d->clamp('x', 0, 60),
            'No subquery: the reports SUM() this expression, and SQL Server refuses an aggregate over a subquery.'
        );
        $this->assertSame(
            'CASE WHEN a IS NULL OR b IS NULL THEN NULL WHEN a >= b THEN a ELSE b END',
            $d->greatest('a', 'b')
        );

        $this->assertSame('STRING_AGG(CAST(x AS NVARCHAR(MAX)), CHAR(31))', $d->groupConcatDistinct('x'));
        $this->assertSame('Algebra, biology', $d->distinctList("biology\x1FAlgebra\x1Fbiology"));
        $this->assertNull($d->distinctList(null));
        $this->assertSame('b, a, b', (new ReportSqlDialect(new MySQLPlatform()))->distinctList('b, a, b'));
    }

    public function testOracleExpressions(): void
    {
        $d = new ReportSqlDialect(new OraclePlatform());
        $this->assertSame("TO_CHAR(login_date, 'YYYY-MM')", $d->dateFormat('login_date', '%Y-%m'));
        $this->assertSame("TO_CHAR(login_date, 'YYYY-MM-DD HH24:')", $d->dateFormat('login_date', '%Y-%m-%d %H:'));
        $this->assertSame(
            "TO_CHAR(MOD(TO_NUMBER(TO_CHAR(login_date, 'J')) + 1, 7))",
            $d->dateFormat('login_date', '%w'),
            'The weekday must not depend on the territory of the session: 0 is Sunday, as in MySQL.'
        );
        $this->assertSame('ROUND((CAST(b AS DATE) - CAST(a AS DATE)) * 86400)', $d->secondsBetween('a', 'b'));
        $this->assertSame('LEAST(GREATEST(x, 0), 60)', $d->clamp('x', 0, 60));
        $this->assertSame('GREATEST(a, b)', $d->greatest('a', 'b'));
        $this->assertSame("TRIM(COALESCE(a, '') || ' ' || COALESCE(b, ''))", $d->concatWords('a', 'b'));
        $this->assertSame("(DATE '1970-01-01' + t / 86400)", $d->fromUnixTime('t'));
        $this->assertSame("LISTAGG(DISTINCT x, ', ') WITHIN GROUP (ORDER BY x)", $d->groupConcatDistinct('x'));

        $this->expectException(InvalidArgumentException::class);
        $d->dateFormat('a', '%Y-%w');
    }

    public function testUnknownPlatformIsRejected(): void
    {
        $d = new ReportSqlDialect(new DB2Platform());
        $this->expectException(LogicException::class);
        $d->secondsBetween('a', 'b');
    }

    public function testUnknownPlatformIsRejectedForDateFormat(): void
    {
        $this->expectException(LogicException::class);
        (new ReportSqlDialect(new DB2Platform()))->dateFormat('a', '%Y');
    }

    public function testUnknownPlatformIsRejectedForClamp(): void
    {
        $this->expectException(LogicException::class);
        (new ReportSqlDialect(new DB2Platform()))->clamp('a', 0, 1);
    }

    public function testColumnsAreValidated(): void
    {
        $d = new ReportSqlDialect(new MySQLPlatform());
        $this->assertSame(
            'TIMESTAMPDIFF(SECOND, a, COALESCE(b, c))',
            $d->secondsBetween('a', 'COALESCE(b, c)')
        );
        $this->expectException(InvalidArgumentException::class);
        $d->secondsBetween('a', 'b); DROP TABLE user; --');
    }

    public function testFormatIsValidated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ReportSqlDialect(new MySQLPlatform()))->dateFormat('a', "%Y'); DROP");
    }

    public function testWeekdayTokenCannotBeMixedOnPostgreSql(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ReportSqlDialect(new PostgreSQLPlatform()))->dateFormat('a', '%Y %w');
    }

    public function testSessionTimeLimitBuildsTheSameCapAsTheLegacyFragment(): void
    {
        $d = new ReportSqlDialect(new MySQLPlatform());
        $this->assertSame(
            SessionTimeLimit::sqlForSeconds('l.login_date', 'l.logout_date', 360),
            SessionTimeLimit::sqlForSecondsWithDialect($d, 'l.login_date', 'l.logout_date', 360)
        );
        $this->assertSame(
            SessionTimeLimit::sqlForSeconds('login_date', 'COALESCE(logout_date, login_date)', 0),
            SessionTimeLimit::sqlForSecondsWithDialect($d, 'login_date', 'COALESCE(logout_date, login_date)', -5)
        );
    }
}
