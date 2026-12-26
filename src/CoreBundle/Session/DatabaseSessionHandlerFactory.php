<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Session;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\DBAL\Exception\MalformedDsnException;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Builds the PDO session handler (php_session table) for the database system the platform runs on:
 * the historical MySQL/MariaDB connection from the DATABASE_* variables, or the one of DATABASE_URL
 * (SQLite, PostgreSQL, SQL Server, Oracle) when it is set.
 *
 * The handler opens its own PDO connection (it needs it apart from the ORM's transactions), so the
 * DSN is built here and not taken from Doctrine.
 */
final class DatabaseSessionHandlerFactory
{
    public const TABLE = 'php_session';

    public static function create(
        ?string $databaseUrl,
        string $host,
        string $port,
        string $name,
        string $user,
        string $password,
        string $nameSuffix = '',
    ): PdoSessionHandler {
        $parsed = self::parseUrl($databaseUrl);
        $driver = (string) ($parsed['driver'] ?? 'pdo_mysql');

        if ('pdo_sqlite' === $driver) {
            return new PdoSessionHandler('sqlite:'.(string) ($parsed['path'] ?? ''), ['db_table' => self::TABLE]);
        }

        if ('pdo_pgsql' === $driver) {
            $dsn = 'pgsql:host='.($parsed['host'] ?? '')
                .(isset($parsed['port']) ? ';port='.$parsed['port'] : '')
                .';dbname='.($parsed['dbname'] ?? '').$nameSuffix;

            return new PdoSessionHandler($dsn, [
                'db_table' => self::TABLE,
                'db_username' => (string) ($parsed['user'] ?? ''),
                'db_password' => (string) ($parsed['password'] ?? ''),
            ]);
        }

        if (\in_array($driver, ['pdo_sqlsrv', 'sqlsrv'], true)) {
            // Needs the pdo_sqlsrv extension, like the connection of the ORM. A self-signed certificate is trusted only
            // when the URL says so (?trustServerCertificate=1, the spelling the installer writes and the ORM
            // connection reads; the driver's own spelling is accepted too).
            $trust = $parsed['trustServerCertificate'] ?? $parsed['TrustServerCertificate'] ?? null;
            $dsn = 'sqlsrv:Server='.($parsed['host'] ?? '')
                .(isset($parsed['port']) ? ','.$parsed['port'] : '')
                .';Database='.($parsed['dbname'] ?? '').$nameSuffix
                .(null !== $trust ? ';TrustServerCertificate='.(int) $trust : '');

            return new PdoSessionHandler($dsn, [
                'db_table' => self::TABLE,
                'db_username' => (string) ($parsed['user'] ?? ''),
                'db_password' => (string) ($parsed['password'] ?? ''),
            ]);
        }

        if (\in_array($driver, ['oci8', 'pdo_oci'], true)) {
            // Needs the pdo_oci extension (the ORM itself uses oci8) once sessions are stored in the database, which is
            // off by default. Creating the table does not need it (SessionTableSchemaListener). The dbname of the URL
            // is the service name.
            $dsn = 'oci:dbname=//'.($parsed['host'] ?? '')
                .(isset($parsed['port']) ? ':'.$parsed['port'] : '')
                .'/'.($parsed['dbname'] ?? '').$nameSuffix.';charset=AL32UTF8';

            return new PdoSessionHandler($dsn, [
                'db_table' => self::TABLE,
                'db_username' => (string) ($parsed['user'] ?? ''),
                'db_password' => (string) ($parsed['password'] ?? ''),
            ]);
        }

        if ('pdo_mysql' === $driver && [] !== $parsed) {
            $host = (string) ($parsed['host'] ?? $host);
            $port = (string) ($parsed['port'] ?? $port);
            $name = (string) ($parsed['dbname'] ?? $name);
            $user = (string) ($parsed['user'] ?? $user);
            $password = (string) ($parsed['password'] ?? $password);
        }

        return new PdoSessionHandler(
            'mysql:host='.$host.';port='.$port.';dbname='.$name.$nameSuffix.';charset=utf8mb4',
            [
                'db_table' => self::TABLE,
                'db_username' => $user,
                'db_password' => $password,
            ]
        );
    }

    /**
     * @return array<string, mixed> Empty when there is no (valid) URL
     */
    private static function parseUrl(?string $databaseUrl): array
    {
        if (null === $databaseUrl || '' === $databaseUrl) {
            return [];
        }

        try {
            return (new DsnParser(ConnectionFactory::DEFAULT_SCHEME_MAP))->parse($databaseUrl);
        } catch (MalformedDsnException) {
            return [];
        }
    }
}
