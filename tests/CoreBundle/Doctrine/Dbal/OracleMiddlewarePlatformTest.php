<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\Oracle12cPlatform;
use Chamilo\CoreBundle\Doctrine\Dbal\OracleMiddleware;
use Doctrine\DBAL\Driver\OCI8\Driver as Oci8Driver;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySqlDriver;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\VersionAwarePlatformDriver;
use PHPUnit\Framework\TestCase;

/**
 * DBAL cuts every Oracle identifier to 30 characters (the limit of Oracle 12.1). Chamilo supports Oracle 12.2 and
 * newer, which accept 128 bytes: the middleware gives DBAL a platform that says so, whichever way DBAL asks for it
 * (it asks for the platform of the server version once connected), and leaves MySQL alone.
 */
final class OracleMiddlewarePlatformTest extends TestCase
{
    public function testOraclePlatformAcceptsOracle12cIdentifiers(): void
    {
        self::assertSame(30, (new OraclePlatform())->getMaxIdentifierLength(), 'This is what DBAL does by itself.');
        self::assertSame(128, (new Oracle12cPlatform())->getMaxIdentifierLength());
    }

    public function testBothWaysOfAskingForThePlatformGiveTheLongIdentifierOne(): void
    {
        $driver = (new OracleMiddleware())->wrap(new Oci8Driver());
        self::assertInstanceOf(VersionAwarePlatformDriver::class, $driver);

        self::assertInstanceOf(Oracle12cPlatform::class, $driver->getDatabasePlatform());
        self::assertInstanceOf(Oracle12cPlatform::class, $driver->createDatabasePlatformForVersion('23.6.0.0.0'));
    }

    public function testMySqlKeepsItsOwnPlatform(): void
    {
        $driver = (new OracleMiddleware())->wrap(new MySqlDriver());

        self::assertInstanceOf(MySQLPlatform::class, $driver->getDatabasePlatform());
    }
}
