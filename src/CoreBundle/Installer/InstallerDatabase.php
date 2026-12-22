<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Installer;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PDO;
use Throwable;

use const PHP_QUERY_RFC3986;
use const PHP_VERSION;

/**
 * What the web installer needs to know about the database system the administrator picked:
 * which PHP extension it needs, how its DATABASE_URL is written and, for SQLite, whether the
 * chosen file is a place the installer may use.
 *
 * MySQL/MariaDB keeps its historical configuration (the DATABASE_HOST, DATABASE_PORT, ...
 * variables of .env), so it has no URL here. SQLite, PostgreSQL, SQL Server and Oracle are beta: they are
 * written as a DATABASE_URL, which Doctrine reads over those variables. They are for new installations only
 * (there is no upgrade path to them) and the plugins are not supported on them.
 */
final class InstallerDatabase
{
    public const MYSQL = 'mysql';
    public const SQLITE = 'sqlite';
    public const POSTGRESQL = 'postgresql';
    public const SQLSERVER = 'sqlserver';
    public const ORACLE = 'oracle';

    public const TYPES = [self::MYSQL, self::SQLITE, self::POSTGRESQL, self::SQLSERVER, self::ORACLE];

    /**
     * Relative to the project directory. The file must stay under var/, which the web server writes to.
     */
    public const DEFAULT_SQLITE_PATH = 'var/data/chamilo.sqlite';

    public const DEFAULT_POSTGRESQL_PORT = 5432;
    public const DEFAULT_SQLSERVER_PORT = 1433;
    public const DEFAULT_ORACLE_PORT = 1521;

    /**
     * Tables a Chamilo database always has: finding one means the file already holds a platform.
     */
    private const CHAMILO_TABLES = ['settings', 'settings_current', 'user', 'access_url'];

    /**
     * Any unknown or empty value is the historical MySQL/MariaDB flow.
     */
    public static function normalizeType(mixed $type): string
    {
        $type = \is_string($type) ? strtolower(trim($type)) : '';

        if ('postgres' === $type || 'pgsql' === $type) {
            return self::POSTGRESQL;
        }

        if ('mssql' === $type || 'sqlsrv' === $type || 'pdo_sqlsrv' === $type) {
            return self::SQLSERVER;
        }

        if ('oci8' === $type || 'oci' === $type) {
            return self::ORACLE;
        }

        return \in_array($type, self::TYPES, true) ? $type : self::MYSQL;
    }

    public static function isBeta(string $type): bool
    {
        return self::MYSQL !== self::normalizeType($type);
    }

    /**
     * The DBAL driver name for the database type.
     */
    public static function doctrineDriver(string $type): string
    {
        return match (self::normalizeType($type)) {
            self::SQLITE => 'pdo_sqlite',
            self::POSTGRESQL => 'pdo_pgsql',
            self::SQLSERVER => 'pdo_sqlsrv',
            self::ORACLE => 'oci8',
            default => 'pdo_mysql',
        };
    }

    /**
     * The database systems whose PHP extension is loaded, in the order of TYPES. The installer only offers these.
     *
     * @param (callable(string): bool)|null $extensionLoaded Defaults to extension_loaded(); injectable for tests
     *
     * @return list<string>
     */
    public static function availableTypes(?callable $extensionLoaded = null): array
    {
        $extensionLoaded ??= 'extension_loaded';

        return array_values(array_filter(
            self::TYPES,
            static fn (string $type): bool => (bool) $extensionLoaded(self::requiredExtension($type))
        ));
    }

    /**
     * The type to use for what the form posted: the type itself when its extension is loaded, otherwise the
     * first one that is (an empty list gives MySQL, which the requirements step has already refused).
     *
     * @param list<string> $available
     */
    public static function typeAmong(mixed $type, array $available): string
    {
        $type = self::normalizeType($type);
        if (\in_array($type, $available, true)) {
            return $type;
        }

        return $available[0] ?? self::MYSQL;
    }

    /**
     * Whether the requirements step must refuse to go on: a new installation needs the driver of at least one
     * system; an upgrade only exists for MySQL/MariaDB, so it needs that one.
     *
     * @param list<string> $available
     */
    public static function isDriverMissing(string $installType, array $available): bool
    {
        return 'update' === $installType
            ? !\in_array(self::MYSQL, $available, true)
            : [] === $available;
    }

    public static function requiredExtension(string $type): string
    {
        return self::doctrineDriver($type);
    }

    /**
     * The Debian/Ubuntu package that provides the extension of the type, for the error message.
     */
    public static function packageHint(string $type, string $phpVersion = PHP_VERSION): string
    {
        $branch = implode('.', \array_slice(explode('.', $phpVersion), 0, 2));

        return match (self::normalizeType($type)) {
            self::SQLITE => 'php'.$branch.'-sqlite3',
            self::POSTGRESQL => 'php'.$branch.'-pgsql',
            // Not in the distribution packages: PECL extensions that need the vendor's client libraries.
            self::SQLSERVER => 'pdo_sqlsrv',
            self::ORACLE => 'oci8',
            default => 'php'.$branch.'-mysql',
        };
    }

    /**
     * Null when the PHP extension of the type is loaded, the message to show otherwise.
     *
     * @param (callable(string): bool)|null $extensionLoaded Defaults to extension_loaded(); injectable for tests
     */
    public static function missingExtensionMessage(
        string $type,
        ?callable $extensionLoaded = null,
        string $phpVersion = PHP_VERSION
    ): ?string {
        $extensionLoaded ??= 'extension_loaded';
        $extension = self::requiredExtension($type);

        if ($extensionLoaded($extension)) {
            return null;
        }

        if (self::SQLSERVER === self::normalizeType($type)) {
            return 'The PHP extension pdo_sqlsrv is not available. Install it from PECL (pecl install pdo_sqlsrv) after the Microsoft ODBC Driver for SQL Server, enable it and restart the web server.';
        }

        if (self::ORACLE === self::normalizeType($type)) {
            return 'The PHP extension oci8 is not available. Install it from PECL (pecl install oci8) after the Oracle Instant Client libraries, enable it and restart the web server.';
        }

        return \sprintf(
            'The PHP extension %s is not available. On Debian or Ubuntu, install the package %s and restart the web server.',
            $extension,
            self::packageHint($type, $phpVersion)
        );
    }

    /**
     * PostgreSQL compares text case-sensitively. The identity columns (username, e-mail, course code...) use the
     * citext extension to behave like MySQL/MariaDB, where "Admin" and "admin" are the same login.
     */
    public static function citextRequiredMessage(string $detail = ''): string
    {
        return 'The citext extension is required: ask your database administrator to run CREATE EXTENSION citext in the database '
            .'(it is part of the postgresql-contrib package on some systems).'
            .('' !== $detail ? ' Server answer: '.$detail : '');
    }

    /**
     * Whether the server ships the citext extension (installed or not), on a PostgreSQL connection.
     */
    public static function isCitextAvailable(Connection $connection): bool
    {
        return false !== $connection->fetchOne("SELECT 1 FROM pg_available_extensions WHERE name = 'citext'");
    }

    /**
     * Creates the citext extension in the database the connection points to (a trusted extension since
     * PostgreSQL 13: the owner of the database may create it). Returns the message to show, null when it is there.
     */
    public static function createCitextExtension(Connection $connection): ?string
    {
        try {
            $connection->executeStatement('CREATE EXTENSION IF NOT EXISTS citext');
        } catch (Throwable $e) {
            return self::citextRequiredMessage($e->getMessage());
        }

        return null;
    }

    /**
     * The DATABASE_URL of a SQLite or PostgreSQL database, null for MySQL/MariaDB (which keeps the
     * DATABASE_HOST, DATABASE_PORT, ... variables).
     *
     * SQL Server and Oracle are written as DBAL's own URL schemes: pdo-sqlsrv:// and oci8:// (the name is the
     * service name on Oracle, where the user is the schema owner and must already exist).
     *
     * @param array{host?: string, port?: int|string, user?: string, password?: string, name?: string, path?: string, serverVersion?: string, trustServerCertificate?: bool} $parameters
     */
    public static function buildUrl(string $type, array $parameters): ?string
    {
        switch (self::normalizeType($type)) {
            case self::SQLITE:
                $path = (string) ($parameters['path'] ?? '');
                if ('' === $path || !str_starts_with($path, '/')) {
                    throw new InvalidArgumentException('The SQLite database path must be absolute.');
                }

                // sqlite:/// + /absolute/path: the path keeps its own leading slash.
                return 'sqlite:///'.str_replace('%2F', '/', rawurlencode($path));

            case self::POSTGRESQL:
                $host = (string) ($parameters['host'] ?? '');
                $name = (string) ($parameters['name'] ?? '');
                if ('' === $host || '' === $name) {
                    throw new InvalidArgumentException('The PostgreSQL host and database name are required.');
                }

                $port = (int) ($parameters['port'] ?? 0);
                if ($port <= 0) {
                    $port = self::DEFAULT_POSTGRESQL_PORT;
                }

                $credentials = rawurlencode((string) ($parameters['user'] ?? ''));
                if ('' !== (string) ($parameters['password'] ?? '')) {
                    $credentials .= ':'.rawurlencode((string) $parameters['password']);
                }

                $query = [];
                $serverVersion = (string) ($parameters['serverVersion'] ?? '');
                if ('' !== $serverVersion) {
                    $query['serverVersion'] = $serverVersion;
                }
                $query['charset'] = 'utf8';

                return 'postgresql://'
                    .('' !== $credentials ? $credentials.'@' : '')
                    .(str_contains($host, ':') ? '['.$host.']' : $host)
                    .':'.$port
                    .'/'.rawurlencode($name)
                    .'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

            case self::SQLSERVER:
            case self::ORACLE:
                $isOracle = self::ORACLE === self::normalizeType($type);
                $host = (string) ($parameters['host'] ?? '');
                $name = (string) ($parameters['name'] ?? '');
                if ('' === $host || '' === $name) {
                    throw new InvalidArgumentException($isOracle ? 'The Oracle host and service name are required.' : 'The SQL Server host and database name are required.');
                }

                $port = (int) ($parameters['port'] ?? 0);
                if ($port <= 0) {
                    $port = $isOracle ? self::DEFAULT_ORACLE_PORT : self::DEFAULT_SQLSERVER_PORT;
                }

                $credentials = rawurlencode((string) ($parameters['user'] ?? ''));
                if ('' !== (string) ($parameters['password'] ?? '')) {
                    $credentials .= ':'.rawurlencode((string) $parameters['password']);
                }

                // Oracle: the host:port/name is the connection string of a service. SQL Server: the certificate
                // of a server that signs its own (the default of the container images) is refused unless trusted,
                // and SqlServerMiddleware hands this parameter to the driver.
                $query = $isOracle
                    ? ['service' => 'true', 'charset' => 'AL32UTF8']
                    : (!empty($parameters['trustServerCertificate']) ? ['trustServerCertificate' => '1'] : []);

                return ($isOracle ? 'oci8' : 'pdo-sqlsrv').'://'
                    .('' !== $credentials ? $credentials.'@' : '')
                    .(str_contains($host, ':') ? '['.$host.']' : $host)
                    .':'.$port
                    .'/'.rawurlencode($name)
                    .([] !== $query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');

            default:
                return null;
        }
    }

    /**
     * The port the server of the type listens on by default.
     */
    public static function defaultPort(string $type): int
    {
        return match (self::normalizeType($type)) {
            self::POSTGRESQL => self::DEFAULT_POSTGRESQL_PORT,
            self::SQLSERVER => self::DEFAULT_SQLSERVER_PORT,
            self::ORACLE => self::DEFAULT_ORACLE_PORT,
            default => 3306,
        };
    }

    /**
     * What the database name field of the form may keep. Letters, digits, underscore and hyphen everywhere; an
     * Oracle service name may also hold dots (orclpdb1.example.com).
     */
    public static function sanitizeName(string $type, string $name): string
    {
        $pattern = self::ORACLE === self::normalizeType($type) ? '/[^a-zA-Z0-9_.\-]/' : '/[^a-zA-Z0-9_\-]/';

        return (string) preg_replace($pattern, '', $name);
    }

    /**
     * Oracle has no CREATE DATABASE: the "database" is a service the administrator already runs, and the schema
     * is the user who owns the tables. The installer therefore cannot create it, nor drop what it holds.
     */
    public static function canCreateDatabase(string $type): bool
    {
        return self::ORACLE !== self::normalizeType($type);
    }

    /**
     * SQL Server and Oracle refuse the installation on a database that already has tables, where the other
     * systems drop them: dropping tables one by one cannot get past the foreign keys, and these systems are
     * for new installations only.
     */
    public static function requiresEmptyDatabase(string $type): bool
    {
        return \in_array(self::normalizeType($type), [self::SQLSERVER, self::ORACLE], true);
    }

    /**
     * The first number of the version string the server answers ("16.4 (Debian 16.4-1)" gives "16"),
     * which is what DATABASE_URL's serverVersion expects for PostgreSQL.
     */
    public static function majorVersion(string $version): string
    {
        return 1 === preg_match('/\d+/', $version, $matches) ? $matches[0] : '';
    }

    /**
     * The statement that returns the version of the database server, for the type.
     */
    public static function versionQuery(string $type): string
    {
        return match (self::normalizeType($type)) {
            self::SQLITE => 'SELECT sqlite_version()',
            self::POSTGRESQL => 'SHOW server_version',
            self::SQLSERVER => "SELECT CAST(SERVERPROPERTY('ProductVersion') AS VARCHAR(50))",
            self::ORACLE => 'SELECT version FROM product_component_version WHERE ROWNUM = 1',
            default => 'SELECT VERSION()',
        };
    }

    /**
     * Resolves the path typed in the form to the absolute path of the file, and says why it is not
     * acceptable. The file must live under <projectDir>/var/: the installer runs without any
     * authentication, so it must not be a way to create a file anywhere on the server.
     *
     * @return array{path: string, errors: list<string>}
     */
    public static function resolveSqlitePath(string $input, string $projectDir): array
    {
        $input = trim($input);
        if ('' === $input) {
            $input = self::DEFAULT_SQLITE_PATH;
        }

        if (str_contains($input, "\0") || str_contains($input, "\n") || str_contains($input, "\r")) {
            return ['path' => '', 'errors' => ['The database file path contains forbidden characters.']];
        }

        $projectDir = rtrim($projectDir, '/');
        $absolute = str_starts_with($input, '/') ? $input : $projectDir.'/'.$input;

        // Collapse "." and ".." textually: the file may not exist yet, so realpath() cannot be used.
        $parts = [];
        foreach (explode('/', $absolute) as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }
            if ('..' === $part) {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }
        $absolute = '/'.implode('/', $parts);

        $varDir = $projectDir.'/var';
        if (!str_starts_with($absolute, $varDir.'/') || str_ends_with($input, '/')) {
            return [
                'path' => $absolute,
                'errors' => [\sprintf('The database file must be a file inside the var/ directory (%s).', $varDir)],
            ];
        }

        return ['path' => $absolute, 'errors' => []];
    }

    /**
     * Why the SQLite file at this absolute path cannot be used for a new installation: its directory
     * cannot be written, or it already holds a database with an installed Chamilo (or is not a
     * SQLite database at all). Empty when it can be used.
     *
     * @return list<string>
     */
    public static function validateSqliteFile(string $absolutePath): array
    {
        $directory = \dirname($absolutePath);

        if (!is_dir($directory)) {
            // var/data/ does not exist on a fresh checkout: create it, like the rest of var/.
            if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
                return [\sprintf('The directory %s does not exist and cannot be created.', $directory)];
            }
        }

        if (!is_writable($directory)) {
            return [\sprintf('The directory %s is not writable by the web server.', $directory)];
        }

        if (!file_exists($absolutePath)) {
            return [];
        }

        if (!is_file($absolutePath) || !is_writable($absolutePath)) {
            return [\sprintf('The file %s is not writable by the web server.', $absolutePath)];
        }

        if (0 === filesize($absolutePath)) {
            return [];
        }

        if (!\extension_loaded('pdo_sqlite')) {
            // The requirement check reports the missing extension; nothing more can be said here.
            return [];
        }

        try {
            $pdo = new PDO('sqlite:'.$absolutePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $placeholders = implode(',', array_fill(0, \count(self::CHAMILO_TABLES), '?'));
            $statement = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ($placeholders)");
            $statement->execute(self::CHAMILO_TABLES);
            $found = (int) $statement->fetchColumn();
        } catch (Throwable) {
            return [\sprintf('The file %s exists but is not a readable SQLite database.', $absolutePath)];
        }

        if ($found > 0) {
            return [\sprintf('The file %s already holds an installed Chamilo database. Choose another file or delete it first.', $absolutePath)];
        }

        return [];
    }
}
