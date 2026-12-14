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
 * variables of .env), so it has no URL here. SQLite and PostgreSQL are beta: they are written as a
 * DATABASE_URL, which Doctrine reads over those variables.
 */
final class InstallerDatabase
{
    public const MYSQL = 'mysql';
    public const SQLITE = 'sqlite';
    public const POSTGRESQL = 'postgresql';

    public const TYPES = [self::MYSQL, self::SQLITE, self::POSTGRESQL];

    /**
     * Relative to the project directory. The file must stay under var/, which the web server writes to.
     */
    public const DEFAULT_SQLITE_PATH = 'var/data/chamilo.sqlite';

    public const DEFAULT_POSTGRESQL_PORT = 5432;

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
            default => 'pdo_mysql',
        };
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
     * @param array{host?: string, port?: int|string, user?: string, password?: string, name?: string, path?: string, serverVersion?: string} $parameters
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

            default:
                return null;
        }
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
