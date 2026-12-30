<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Installer\InstallerDatabase;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use PDO;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

/**
 * The database-system part of the web installer (public/main/install/install.lib.php): the connection to the
 * system the administrator picked, the version pinned for it, the DATABASE_URL written into .env, the
 * connection check of the database step and the requirement rows.
 *
 * None of these tests touches the test database: the installer's own static connection (Database::connect) is
 * pointed at throwaway SQLite files and restored afterwards.
 */
final class InstallerDatabaseSystemsTest extends KernelTestCase
{
    private ?object $previousManager = null;
    private ?object $previousConnection = null;

    /**
     * @var list<string>
     */
    private array $cleanup = [];

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        require_once api_get_path(SYS_CODE_PATH).'install/install.lib.php';

        $this->previousManager = $this->staticProperty('em');
        $this->previousConnection = $this->staticProperty('connection');
    }

    protected function tearDown(): void
    {
        $reflection = new ReflectionClass(Database::class);
        $reflection->getProperty('em')->setValue(null, $this->previousManager);
        $reflection->getProperty('connection')->setValue(null, $this->previousConnection);

        foreach ($this->cleanup as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testMysqlIsStillTheDefaultConnection(): void
    {
        connectToDatabase('db.example.test', 'u', 'p', 'chamilo', 3307);

        $params = Database::getConnection()->getParams();
        $this->assertSame('pdo_mysql', $params['driver']);
        $this->assertSame('db.example.test', $params['host']);
        $this->assertSame(3307, $params['port']);
        $this->assertSame('chamilo', $params['dbname']);
    }

    public function testPostgresqlConnectsToTheMaintenanceDatabaseWhenNoneIsGiven(): void
    {
        // Listing and creating databases needs a connection, and PostgreSQL has no "no database" connection.
        connectToDatabase('db.example.test', 'u', 'p', null, 5432, InstallerDatabase::POSTGRESQL);

        $params = Database::getConnection()->getParams();
        $this->assertSame('pdo_pgsql', $params['driver']);
        $this->assertSame('postgres', $params['dbname']);

        connectToDatabase('db.example.test', 'u', 'p', 'chamilo', 5432, InstallerDatabase::POSTGRESQL);
        $this->assertSame('chamilo', Database::getConnection()->getParams()['dbname']);
    }

    public function testSqliteConnectionIsAFileWithNoServerParameters(): void
    {
        connectToDatabase('ignored', 'ignored', 'ignored', 'ignored', 3306, InstallerDatabase::SQLITE, '/tmp/x.sqlite');

        $params = Database::getConnection()->getParams();
        $this->assertSame('pdo_sqlite', $params['driver']);
        $this->assertSame('/tmp/x.sqlite', $params['path']);
        $this->assertArrayNotHasKey('host', $params);
        $this->assertArrayNotHasKey('user', $params);
    }

    public function testServerVersionIsReadWithTheQueryOfTheSystem(): void
    {
        $this->requireSqlite();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $version = getInstallerDatabaseServerVersion($connection, InstallerDatabase::SQLITE);

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', (string) $version);
    }

    public function testPostgresqlVersionIsReducedToItsMajorNumber(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with('SHOW server_version')
            ->willReturn('16.4 (Debian 16.4-1.pgdg120+2)')
        ;

        $this->assertSame('16', getInstallerDatabaseServerVersion($connection, InstallerDatabase::POSTGRESQL));
    }

    public function testMysqlVersionStaysWhole(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with('SELECT VERSION()')
            ->willReturn(' 10.11.2-MariaDB ')
        ;

        $this->assertSame('10.11.2-MariaDB', getInstallerDatabaseServerVersion($connection, InstallerDatabase::MYSQL));
    }

    public function testAnUnreadableVersionIsNullNotAnError(): void
    {
        $failing = $this->createStub(Connection::class);
        $failing->method('fetchOne')->willThrowException($this->createStub(DbalException::class));
        $this->assertNull(getInstallerDatabaseServerVersion($failing, InstallerDatabase::MYSQL));

        $empty = $this->createStub(Connection::class);
        $empty->method('fetchOne')->willReturn(false);
        $this->assertNull(getInstallerDatabaseServerVersion($empty, InstallerDatabase::SQLITE));
    }

    public function testDatabaseUrlIsAddedAfterThePasswordAndSurvivesDotenv(): void
    {
        $envFile = $this->writeEnvFromTemplate();
        $url = (string) InstallerDatabase::buildUrl(InstallerDatabase::POSTGRESQL, [
            'host' => 'db.example.test',
            'port' => 5432,
            'user' => 'chamilo',
            'password' => "it's $(id) \"quoted\" #1",
            'name' => 'chamilo',
            'serverVersion' => '16',
        ]);

        setEnvDatabaseUrl($envFile, $url);

        $values = (new Dotenv())->parse((string) file_get_contents($envFile));
        $this->assertSame($url, $values['DATABASE_URL'], 'the quote and the $() of the password stay literal');
        $this->assertSame('pw', $values['DATABASE_PASSWORD'], 'the MySQL variables stay in the file');
        $this->assertSame(1, substr_count((string) file_get_contents($envFile), "\nDATABASE_URL="));
        $this->assertLessThan(
            (int) strpos((string) file_get_contents($envFile), "\nDATABASE_URL="),
            (int) strpos((string) file_get_contents($envFile), 'DATABASE_PASSWORD=')
        );
    }

    public function testDatabaseUrlReplacesALiveLineAndIgnoresTheCommentedExamples(): void
    {
        $envFile = $this->writeEnvFromTemplate();

        setEnvDatabaseUrl($envFile, 'sqlite:////a.sqlite');
        setEnvDatabaseUrl($envFile, 'sqlite:////b.sqlite');

        $contents = (string) file_get_contents($envFile);
        $this->assertSame(1, preg_match_all('/^DATABASE_URL=/m', $contents));
        $this->assertSame('sqlite:////b.sqlite', (new Dotenv())->parse($contents)['DATABASE_URL']);
        $this->assertStringContainsString('# DATABASE_URL="postgresql://', $contents, 'the documented examples stay');
    }

    public function testDatabaseUrlIsEscapedLikeEveryOtherEnvValue(): void
    {
        // The URL of a SQLite file keeps the characters of its path: a quote must not end the .env value.
        $envFile = $this->writeEnvFromTemplate();
        $url = "sqlite:////var/www/it's \$(id)/chamilo.sqlite";

        setEnvDatabaseUrl($envFile, $url);

        $this->assertSame($url, (new Dotenv())->parse((string) file_get_contents($envFile))['DATABASE_URL']);
    }

    public function testTheMysqlEnvFileHasNoLiveDatabaseUrl(): void
    {
        // MySQL/MariaDB keeps its historical configuration: a live DATABASE_URL would override it.
        $values = (new Dotenv())->parse((string) file_get_contents($this->writeEnvFromTemplate()));

        $this->assertArrayNotHasKey('DATABASE_URL', $values);
        $this->assertSame('mysql-host', $values['DATABASE_HOST']);
    }

    public function testSqliteConnectionCheckAcceptsAFreshFileUnderVar(): void
    {
        $this->requireSqlite();
        $file = $this->varFile();

        $step = display_database_settings_form('new', 'h', 'u', 'p', 'chamilo', 3306, 'sqlite', 'var/'.basename($file));

        $this->assertSame('', $step['dbConnError']);
        $this->assertSame('pdo_sqlite', $step['connParams']['driver']);
        $this->assertSame($file, $step['dbSqliteResolvedPath']);
        $this->assertSame('sqlite', $step['dbDriverForm']);
    }

    public function testSqliteConnectionCheckRefusesAFileOutsideVar(): void
    {
        $this->requireSqlite();

        $outside = sys_get_temp_dir().'/chamilo-outside-'.bin2hex(random_bytes(5)).'.sqlite';
        $this->cleanup[] = $outside;

        $step = display_database_settings_form('new', 'h', 'u', 'p', 'chamilo', 3306, 'sqlite', $outside);

        $this->assertNull($step['connParams']);
        $this->assertStringContainsString('inside the var/ directory', $step['dbConnError']);
        $this->assertFileDoesNotExist($outside);
    }

    public function testSqliteConnectionCheckRefusesAnInstalledChamilo(): void
    {
        $this->requireSqlite();
        $file = $this->varFile();
        $pdo = new PDO('sqlite:'.$file);
        $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY)');
        unset($pdo);

        $step = display_database_settings_form('new', 'h', 'u', 'p', 'chamilo', 3306, 'sqlite', 'var/'.basename($file));

        $this->assertNull($step['connParams']);
        $this->assertStringContainsString('already holds an installed Chamilo', $step['dbConnError']);
    }

    public function testAMissingExtensionIsReportedByTheConnectionCheck(): void
    {
        if (\extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql is installed here.');
        }

        $step = display_database_settings_form('new', 'h', 'u', 'p', 'chamilo', 5432, 'postgresql');

        $this->assertNull($step['connParams']);
        $this->assertStringContainsString('pdo_pgsql', $step['dbConnError']);
        $this->assertStringContainsString('-pgsql', $step['dbConnError']);
    }

    public function testAnUpgradeIsAlwaysMysql(): void
    {
        // The upgrade path only exists for MySQL/MariaDB: a posted driver must not redirect it.
        $step = display_database_settings_form('update', 'h', 'u', 'p', 'chamilo', 3306, 'sqlite', 'var/x.sqlite');

        $this->assertSame('mysql', $step['dbDriverForm']);
    }

    public function testRequirementsListEveryDatabaseDriverInItsOwnGroupAsOptional(): void
    {
        // index.php records the memory limit before raising it; the requirement table compares against it.
        $GLOBALS['originalMemoryLimit'] = \ini_get('memory_limit');

        $requirements = display_requirements('new', false);

        // The database drivers are not among the general extensions any more.
        foreach ($requirements['extensions'] as $extension) {
            $this->assertStringNotContainsString('SQLite', $extension['title']);
            $this->assertStringNotContainsString('PostgreSQL', $extension['title']);
            $this->assertStringNotContainsString('MySQL', $extension['title']);
        }

        $rows = [];
        foreach ($requirements['databaseExtensions'] as $extension) {
            $rows[$extension['type']] = $extension;
        }

        $this->assertEqualsCanonicalizing(InstallerDatabase::TYPES, array_keys($rows));
        $this->assertCount(\count(InstallerDatabase::TYPES), $rows);
        foreach ($rows as $type => $row) {
            // One missing driver is a warning, never an error: it is the absence of all of them that blocks.
            $this->assertNotSame('danger', $row['status']['severity'], $type);
            $this->assertSame(
                \extension_loaded(InstallerDatabase::requiredExtension($type)) ? 'success' : 'warning',
                $row['status']['severity'],
                $type
            );
        }
        $this->assertSame('SQL Server (beta) support', $rows[InstallerDatabase::SQLSERVER]['title']);
        $this->assertSame('Oracle (beta) support', $rows[InstallerDatabase::ORACLE]['title']);
        $this->assertSame(InstallerDatabase::availableTypes(), $requirements['databaseSystemsAvailable']);
    }

    public function testRequirementsFollowTheDriversOfTheServer(): void
    {
        $GLOBALS['originalMemoryLimit'] = \ini_get('memory_limit');

        $requirements = display_requirements('new', false);

        $this->assertSame(
            InstallerDatabase::isDriverMissing('new', $requirements['databaseSystemsAvailable']),
            $requirements['databaseDriverMissing']
        );
        if ($requirements['databaseDriverMissing']) {
            $this->assertTrue($requirements['installError']);
        }
    }

    private function requireSqlite(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
    }

    private function varFile(): string
    {
        $file = api_get_path(SYMFONY_SYS_PATH).'var/installer-test-'.bin2hex(random_bytes(5)).'.sqlite';
        $this->cleanup[] = $file;

        return $file;
    }

    private function writeEnvFromTemplate(): string
    {
        $envFile = sys_get_temp_dir().'/chamilo-env-'.bin2hex(random_bytes(5));
        $this->cleanup[] = $envFile;

        updateEnvFile(
            api_get_path(SYMFONY_SYS_PATH).'.env.dist',
            $envFile,
            [
                '{{DATABASE_HOST}}' => 'mysql-host',
                '{{DATABASE_PORT}}' => '3306',
                '{{DATABASE_NAME}}' => 'chamilo',
                '{{DATABASE_USER}}' => 'root',
                '{{DATABASE_PASSWORD}}' => 'pw',
                '{{APP_INSTALLED}}' => 1,
                '{{APP_ENCRYPT_METHOD}}' => 'bcrypt',
                '{{APP_SECRET}}' => 'secret',
                '{{DB_MANAGER_ENABLED}}' => '0',
                '{{SOFTWARE_NAME}}' => 'Chamilo',
                '{{SOFTWARE_URL}}' => 'https://chamilo.org',
                '{{DENY_DELETE_USERS}}' => '0',
                '{{HOSTING_TOTAL_SIZE_LIMIT}}' => '0',
                '{{THEME_FALLBACK}}' => 'chamilo',
                '{{PACKAGER}}' => 'chamilo',
                '{{DEFAULT_TEMPLATE}}' => 'default',
                '{{ADMIN_CHAMILO_ANNOUNCEMENTS_DISABLE}}' => '0',
                '{{SCIM_TOKEN}}' => 'token',
            ]
        );

        return $envFile;
    }

    private function staticProperty(string $name): ?object
    {
        $property = (new ReflectionClass(Database::class))->getProperty($name);

        return $property->isInitialized() ? $property->getValue() : null;
    }
}
