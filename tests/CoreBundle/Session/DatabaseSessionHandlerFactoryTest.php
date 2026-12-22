<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Session;

use Chamilo\CoreBundle\Session\DatabaseSessionHandlerFactory;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * The php_session handler opens its own PDO connection, so its DSN must match the database system:
 * the MySQL one stays exactly what services.yaml always built.
 */
final class DatabaseSessionHandlerFactoryTest extends TestCase
{
    private static function dsnOf(PdoSessionHandler $handler): string
    {
        return (string) (new ReflectionProperty(PdoSessionHandler::class, 'dsn'))->getValue($handler);
    }

    private static function property(PdoSessionHandler $handler, string $name): mixed
    {
        return (new ReflectionProperty(PdoSessionHandler::class, $name))->getValue($handler);
    }

    public function testNoUrlBuildsTheHistoricalMySqlDsn(): void
    {
        foreach ([null, ''] as $url) {
            $handler = DatabaseSessionHandlerFactory::create($url, 'db.local', '3307', 'chamilo', 'u', 'p', '_test');

            self::assertSame('mysql:host=db.local;port=3307;dbname=chamilo_test;charset=utf8mb4', self::dsnOf($handler));
            self::assertSame('u', self::property($handler, 'username'));
            self::assertSame('p', self::property($handler, 'password'));
            self::assertSame('php_session', self::property($handler, 'table'));
        }
    }

    public function testSqliteUrlUsesTheFileAndNoCredentials(): void
    {
        $handler = DatabaseSessionHandlerFactory::create('sqlite:////var/www/chamilo/var/data/chamilo.sqlite', '', '', '', '', '');

        self::assertSame('sqlite:/var/www/chamilo/var/data/chamilo.sqlite', self::dsnOf($handler));
    }

    public function testPostgreSqlUrlUsesItsHostPortAndCredentials(): void
    {
        $handler = DatabaseSessionHandlerFactory::create('postgresql://pg%40user:s3cr%2Ft@db.example:6543/chamilo?serverVersion=16', 'x', '1', 'x', 'x', 'x');

        self::assertSame('pgsql:host=db.example;port=6543;dbname=chamilo', self::dsnOf($handler));
        self::assertSame('pg@user', self::property($handler, 'username'));
        self::assertSame('s3cr/t', self::property($handler, 'password'));
    }

    public function testSqlServerUrlUsesItsServerPortAndCredentials(): void
    {
        $handler = DatabaseSessionHandlerFactory::create('pdo-sqlsrv://sa:s3cr%2Ft@db.example:1433/chamilo', 'x', '1', 'x', 'x', 'x', '_test');

        self::assertSame('sqlsrv:Server=db.example,1433;Database=chamilo_test', self::dsnOf($handler));
        self::assertSame('sa', self::property($handler, 'username'));
        self::assertSame('s3cr/t', self::property($handler, 'password'));
    }

    public function testSqlServerUrlTrustsTheCertificateInEitherSpelling(): void
    {
        // The installer writes trustServerCertificate (what the ORM connection reads); a session connection that
        // ignored it would be refused by a server with a self-signed certificate, and the installation would stop.
        foreach (['trustServerCertificate', 'TrustServerCertificate'] as $key) {
            $handler = DatabaseSessionHandlerFactory::create('pdo-sqlsrv://sa:x@db.example:1433/chamilo?'.$key.'=1', 'x', '1', 'x', 'x', 'x');

            self::assertSame('sqlsrv:Server=db.example,1433;Database=chamilo;TrustServerCertificate=1', self::dsnOf($handler), $key);
        }

        $handler = DatabaseSessionHandlerFactory::create('pdo-sqlsrv://sa:x@db.example:1433/chamilo', 'x', '1', 'x', 'x', 'x');
        self::assertStringNotContainsString('TrustServerCertificate', self::dsnOf($handler), 'the certificate is trusted only when asked');
    }

    public function testOracleUrlUsesTheServiceNameAndTheCredentials(): void
    {
        $handler = DatabaseSessionHandlerFactory::create('oci8://chamilo:s3cr%2Ft@db.example:1521/FREEPDB1?service=true', 'x', '1', 'x', 'x', 'x');

        self::assertSame('oci:dbname=//db.example:1521/FREEPDB1;charset=AL32UTF8', self::dsnOf($handler));
        self::assertSame('chamilo', self::property($handler, 'username'));
        self::assertSame('s3cr/t', self::property($handler, 'password'));
    }

    public function testMySqlUrlWinsOverTheDatabaseVariables(): void
    {
        $handler = DatabaseSessionHandlerFactory::create('mysql://urluser:urlpass@urlhost:3310/urldb', 'db.local', '3307', 'chamilo', 'u', 'p');

        self::assertSame('mysql:host=urlhost;port=3310;dbname=urldb;charset=utf8mb4', self::dsnOf($handler));
        self::assertSame('urluser', self::property($handler, 'username'));
    }
}
