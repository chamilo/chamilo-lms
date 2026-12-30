<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\ExtraFieldFlagSql;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use PHPUnit\Framework\TestCase;

/**
 * An extra field value is a text column: MySQL/MariaDB keep the historical comparison with the number 1 (which also
 * accepts "1abc"), the other platforms compare with the text '1' because PostgreSQL has no text = integer operator, and
 * Oracle (the text is a CLOB there) can only compare it with LIKE.
 */
final class ExtraFieldFlagSqlTest extends TestCase
{
    private function connection(AbstractPlatform $platform): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        return $connection;
    }

    public function testMySqlAndMariaDbKeepTheNumericComparison(): void
    {
        foreach ([new MySQLPlatform(), new MariaDBPlatform()] as $platform) {
            $this->assertSame('v.field_value = 1', ExtraFieldFlagSql::isOne($this->connection($platform), 'v.field_value'));
        }
    }

    public function testOracleComparesItsClobWithLike(): void
    {
        $this->assertSame("fv.fieldValue LIKE '1'", ExtraFieldFlagSql::isOne($this->connection(new OraclePlatform()), 'fv.fieldValue'));
    }

    public function testOtherPlatformsCompareWithTheText(): void
    {
        foreach ([new PostgreSQLPlatform(), new SqlitePlatform()] as $platform) {
            $this->assertSame("fv.fieldValue = '1'", ExtraFieldFlagSql::isOne($this->connection($platform), 'fv.fieldValue'));
        }
    }
}
