<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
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

    public function testUnknownPlatformIsRejected(): void
    {
        $d = new ReportSqlDialect(new SQLServerPlatform());
        $this->expectException(LogicException::class);
        $d->secondsBetween('a', 'b');
    }

    public function testUnknownPlatformIsRejectedForDateFormat(): void
    {
        $this->expectException(LogicException::class);
        (new ReportSqlDialect(new SQLServerPlatform()))->dateFormat('a', '%Y');
    }

    public function testUnknownPlatformIsRejectedForClamp(): void
    {
        $this->expectException(LogicException::class);
        (new ReportSqlDialect(new SQLServerPlatform()))->clamp('a', 0, 1);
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
