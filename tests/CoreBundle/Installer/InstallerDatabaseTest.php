<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Installer;

use Chamilo\CoreBundle\Installer\InstallerDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Tools\DsnParser;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The installer lets the administrator pick MySQL/MariaDB (default), SQLite or PostgreSQL (both beta).
 * These tests pin what a wrong choice would otherwise break silently: a DATABASE_URL Doctrine reads
 * differently from what was typed, a missing PHP extension reported late, a SQLite file written
 * outside var/ or over an installed platform.
 */
final class InstallerDatabaseTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/chamilo-installer-db-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir.'/var', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->projectDir);
    }

    #[DataProvider('normalizeProvider')]
    public function testNormalizeTypeFallsBackToMysql(mixed $input, string $expected): void
    {
        // A tampered or missing form value must never select an unfinished driver by accident.
        $this->assertSame($expected, InstallerDatabase::normalizeType($input));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function normalizeProvider(): iterable
    {
        yield 'empty' => ['', InstallerDatabase::MYSQL];

        yield 'null' => [null, InstallerDatabase::MYSQL];

        yield 'array' => [['sqlite'], InstallerDatabase::MYSQL];

        yield 'unknown' => ['oracle', InstallerDatabase::MYSQL];

        yield 'mysql' => ['mysql', InstallerDatabase::MYSQL];

        yield 'sqlite' => ['sqlite', InstallerDatabase::SQLITE];

        yield 'sqlite padded and uppercase' => [' SQLite ', InstallerDatabase::SQLITE];

        yield 'postgresql' => ['postgresql', InstallerDatabase::POSTGRESQL];

        yield 'postgres alias' => ['postgres', InstallerDatabase::POSTGRESQL];

        yield 'pgsql alias' => ['pgsql', InstallerDatabase::POSTGRESQL];
    }

    public function testOnlySqliteAndPostgresqlAreBeta(): void
    {
        $this->assertFalse(InstallerDatabase::isBeta(InstallerDatabase::MYSQL));
        $this->assertFalse(InstallerDatabase::isBeta('garbage'));
        $this->assertTrue(InstallerDatabase::isBeta(InstallerDatabase::SQLITE));
        $this->assertTrue(InstallerDatabase::isBeta(InstallerDatabase::POSTGRESQL));
    }

    public function testDoctrineDriverAndExtensionPerType(): void
    {
        $this->assertSame('pdo_mysql', InstallerDatabase::doctrineDriver(InstallerDatabase::MYSQL));
        $this->assertSame('pdo_sqlite', InstallerDatabase::doctrineDriver(InstallerDatabase::SQLITE));
        $this->assertSame('pdo_pgsql', InstallerDatabase::doctrineDriver(InstallerDatabase::POSTGRESQL));
        $this->assertSame('pdo_pgsql', InstallerDatabase::requiredExtension(InstallerDatabase::POSTGRESQL));
    }

    public function testMissingExtensionNamesTheExtensionAndThePackage(): void
    {
        $loaded = [];
        $checker = static function (string $extension) use (&$loaded): bool {
            $loaded[] = $extension;

            return false;
        };

        $message = InstallerDatabase::missingExtensionMessage(InstallerDatabase::POSTGRESQL, $checker, '8.5.1');

        $this->assertSame(['pdo_pgsql'], $loaded, 'only the extension of the chosen system is checked');
        $this->assertStringContainsString('pdo_pgsql', (string) $message);
        $this->assertStringContainsString('php8.5-pgsql', (string) $message);

        $message = InstallerDatabase::missingExtensionMessage(InstallerDatabase::SQLITE, $checker, '8.3.7');
        $this->assertStringContainsString('pdo_sqlite', (string) $message);
        $this->assertStringContainsString('php8.3-sqlite3', (string) $message);
    }

    public function testNoMessageWhenTheExtensionIsLoaded(): void
    {
        $this->assertNull(InstallerDatabase::missingExtensionMessage(
            InstallerDatabase::SQLITE,
            static fn (string $extension): bool => 'pdo_sqlite' === $extension
        ));
        // The other system's extension being absent is irrelevant.
        $this->assertNull(InstallerDatabase::missingExtensionMessage(
            InstallerDatabase::MYSQL,
            static fn (string $extension): bool => 'pdo_mysql' === $extension
        ));
        $this->assertNotNull(InstallerDatabase::missingExtensionMessage(
            InstallerDatabase::MYSQL,
            static fn (string $extension): bool => 'pdo_sqlite' === $extension
        ));
    }

    public function testMysqlKeepsItsHistoricalVariablesAndHasNoUrl(): void
    {
        $this->assertNull(InstallerDatabase::buildUrl(InstallerDatabase::MYSQL, [
            'host' => 'localhost',
            'user' => 'root',
            'name' => 'chamilo',
        ]));
    }

    #[DataProvider('sqlitePathProvider')]
    public function testSqliteUrlRoundTripsThroughDoctrine(string $path): void
    {
        $url = InstallerDatabase::buildUrl(InstallerDatabase::SQLITE, ['path' => $path]);

        $params = (new DsnParser(['sqlite' => 'pdo_sqlite']))->parse((string) $url);

        $this->assertSame('pdo_sqlite', $params['driver']);
        $this->assertSame($path, $params['path']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sqlitePathProvider(): iterable
    {
        yield 'plain' => ['/var/www/chamilo/var/data/chamilo.sqlite'];

        yield 'space' => ['/var/www/my site/var/data/chamilo.sqlite'];

        yield 'url delimiters' => ['/var/www/a#b?c%d/var/chamilo.sqlite'];
    }

    public function testSqliteUrlNeedsAnAbsolutePath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        InstallerDatabase::buildUrl(InstallerDatabase::SQLITE, ['path' => 'var/data/chamilo.sqlite']);
    }

    public function testPostgresqlUrlEncodesCredentialsAndRoundTrips(): void
    {
        $password = 'p@ss:w/ord%#?&=\'"$ ';
        $url = InstallerDatabase::buildUrl(InstallerDatabase::POSTGRESQL, [
            'host' => 'db.example.org',
            'port' => '5433',
            'user' => 'cham:i/lo@team',
            'password' => $password,
            'name' => 'chamilo_db',
            'serverVersion' => '16',
        ]);

        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse((string) $url);

        $this->assertSame('pdo_pgsql', $params['driver']);
        $this->assertSame('db.example.org', $params['host']);
        $this->assertSame(5433, $params['port']);
        $this->assertSame('cham:i/lo@team', $params['user']);
        $this->assertSame($password, $params['password']);
        $this->assertSame('chamilo_db', $params['dbname']);
        $this->assertSame('16', $params['serverVersion']);
        $this->assertSame('utf8', $params['charset']);
    }

    public function testPostgresqlUrlDefaultsThePortAndOmitsAnEmptyPasswordAndVersion(): void
    {
        $url = (string) InstallerDatabase::buildUrl(InstallerDatabase::POSTGRESQL, [
            'host' => '127.0.0.1',
            'port' => 0,
            'user' => 'chamilo',
            'password' => '',
            'name' => 'chamilo',
        ]);

        $this->assertSame('postgresql://chamilo@127.0.0.1:5432/chamilo?charset=utf8', $url);
    }

    public function testPostgresqlUrlRequiresHostAndDatabaseName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        InstallerDatabase::buildUrl(InstallerDatabase::POSTGRESQL, ['host' => '', 'name' => 'chamilo']);
    }

    public function testMajorVersionKeepsTheFirstNumber(): void
    {
        $this->assertSame('16', InstallerDatabase::majorVersion('16.4 (Debian 16.4-1.pgdg120+2)'));
        $this->assertSame('9', InstallerDatabase::majorVersion('9.6.24'));
        $this->assertSame('', InstallerDatabase::majorVersion('unknown'));
    }

    public function testVersionQueryPerType(): void
    {
        $this->assertSame('SELECT VERSION()', InstallerDatabase::versionQuery(InstallerDatabase::MYSQL));
        $this->assertSame('SELECT sqlite_version()', InstallerDatabase::versionQuery(InstallerDatabase::SQLITE));
        $this->assertSame('SHOW server_version', InstallerDatabase::versionQuery(InstallerDatabase::POSTGRESQL));
    }

    public function testEmptyPathDefaultsUnderVar(): void
    {
        $resolved = InstallerDatabase::resolveSqlitePath('  ', $this->projectDir);

        $this->assertSame([], $resolved['errors']);
        $this->assertSame($this->projectDir.'/'.InstallerDatabase::DEFAULT_SQLITE_PATH, $resolved['path']);
    }

    public function testRelativePathResolvesAgainstTheProjectAndCollapsesDots(): void
    {
        $resolved = InstallerDatabase::resolveSqlitePath('var/./data/../other.sqlite', $this->projectDir.'/');

        $this->assertSame([], $resolved['errors']);
        $this->assertSame($this->projectDir.'/var/other.sqlite', $resolved['path']);
    }

    #[DataProvider('forbiddenPathProvider')]
    public function testPathsOutsideVarAreRefused(string $input): void
    {
        // The installer has no authentication: it must not create a file wherever the server can write.
        $resolved = InstallerDatabase::resolveSqlitePath($input, $this->projectDir);

        $this->assertNotSame([], $resolved['errors'], $input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenPathProvider(): iterable
    {
        yield 'parent escape' => ['var/../../etc/cron.d/x'];

        yield 'config directory' => ['config/chamilo.sqlite'];

        yield 'absolute elsewhere' => ['/tmp/chamilo.sqlite'];

        yield 'the project root' => ['chamilo.sqlite'];

        yield 'var directory itself' => ['var'];

        yield 'trailing slash' => ['var/data/'];

        yield 'sibling prefix' => ['variable/chamilo.sqlite'];

        yield 'null byte' => ["var/data/a\0.sqlite"];

        yield 'line break' => ["var/data/a\nb.sqlite"];
    }

    public function testNewFileInAMissingDirectoryIsAcceptedAndTheDirectoryCreated(): void
    {
        $file = $this->projectDir.'/var/data/chamilo.sqlite';

        $this->assertSame([], InstallerDatabase::validateSqliteFile($file));
        $this->assertDirectoryExists($this->projectDir.'/var/data');
    }

    public function testDirectoryThatCannotBeCreatedIsReported(): void
    {
        // A regular file where the directory should be.
        file_put_contents($this->projectDir.'/var/data', 'x');

        $errors = InstallerDatabase::validateSqliteFile($this->projectDir.'/var/data/chamilo.sqlite');

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('cannot be created', $errors[0]);
    }

    public function testNonWritableDirectoryIsReported(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('root can write to any directory.');
        }

        mkdir($this->projectDir.'/var/locked', 0555);

        $errors = InstallerDatabase::validateSqliteFile($this->projectDir.'/var/locked/chamilo.sqlite');

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('not writable', $errors[0]);

        chmod($this->projectDir.'/var/locked', 0755);
    }

    public function testEmptyExistingFileIsReused(): void
    {
        $file = $this->projectDir.'/var/chamilo.sqlite';
        touch($file);

        $this->assertSame([], InstallerDatabase::validateSqliteFile($file));
    }

    public function testFileHoldingAnInstalledChamiloIsRefused(): void
    {
        $this->requireSqlite();
        $file = $this->projectDir.'/var/chamilo.sqlite';
        $this->createSqlite($file, 'CREATE TABLE settings (id INTEGER PRIMARY KEY)');

        $errors = InstallerDatabase::validateSqliteFile($file);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('already holds an installed Chamilo', $errors[0]);
    }

    public function testFileWithOnlyForeignTablesIsAccepted(): void
    {
        $this->requireSqlite();
        $file = $this->projectDir.'/var/other.sqlite';
        $this->createSqlite($file, 'CREATE TABLE notes (id INTEGER PRIMARY KEY)');

        $this->assertSame([], InstallerDatabase::validateSqliteFile($file));
    }

    public function testFileThatIsNotASqliteDatabaseIsRefused(): void
    {
        $this->requireSqlite();
        $file = $this->projectDir.'/var/garbage.sqlite';
        file_put_contents($file, str_repeat('not a database ', 50));

        $errors = InstallerDatabase::validateSqliteFile($file);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('not a readable SQLite database', $errors[0]);
    }

    private function requireSqlite(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
    }

    private function createSqlite(string $file, string $sql): void
    {
        $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec($sql);
    }

    private function removeTree(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0755);
            foreach (scandir($path) ?: [] as $entry) {
                if ('.' !== $entry && '..' !== $entry) {
                    $this->removeTree($path.'/'.$entry);
                }
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }

    public function testCitextMessageTellsTheAdministratorWhatToRun(): void
    {
        $message = InstallerDatabase::citextRequiredMessage('permission denied');

        $this->assertStringContainsString('CREATE EXTENSION citext', $message);
        $this->assertStringContainsString('permission denied', $message);
        $this->assertStringNotContainsString('Server answer', InstallerDatabase::citextRequiredMessage());
    }

    public function testCreatingCitextReportsTheServerRefusal(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('executeStatement')
            ->with('CREATE EXTENSION IF NOT EXISTS citext')
            ->willThrowException(new RuntimeException('permission denied to create extension'))
        ;

        $message = InstallerDatabase::createCitextExtension($connection);

        $this->assertStringContainsString('CREATE EXTENSION citext', (string) $message);
        $this->assertStringContainsString('permission denied to create extension', (string) $message);

        $ok = $this->createStub(Connection::class);
        $ok->method('executeStatement')->willReturn(0);
        $this->assertNull(InstallerDatabase::createCitextExtension($ok));
    }

    public function testCitextAvailabilityIsReadFromTheServerCatalogue(): void
    {
        $without = $this->createStub(Connection::class);
        $without->method('fetchOne')->willReturn(false);
        $with = $this->createStub(Connection::class);
        $with->method('fetchOne')->willReturn(1);

        $this->assertFalse(InstallerDatabase::isCitextAvailable($without));
        $this->assertTrue(InstallerDatabase::isCitextAvailable($with));
    }
}
