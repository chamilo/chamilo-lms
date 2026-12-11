<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Schema\PortableSchemaListener;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\PostgreSQLSchemaManager;
use Doctrine\DBAL\Schema\SchemaManagerFactory;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\SchemaListener\PdoSessionHandlerSchemaListener;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * SQLite and PostgreSQL (beta) must be able to create the schema of the entities, but the MySQL/MariaDB
 * DDL is the reference every existing installation and every migration relies on: it must not
 * change because of that. The DDL is only generated here (no database server is needed for it).
 */
final class PortableSchemaListenerTest extends KernelTestCase
{
    public function testMySqlDdlKeepsItsMySqlOnlyDefinitionsAndReusedIndexNames(): void
    {
        $statements = $this->createSchemaSql($this->mysqlEntityManager());
        $ddl = implode(";\n", $statements);

        self::assertStringContainsString(
            "title LONGTEXT NOT NULL COMMENT '(DC2Type:string)'",
            $ddl,
            'resource_node.title keeps its LONGTEXT columnDefinition on MySQL.'
        );
        self::assertStringContainsString(
            'updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
            $ddl,
            'c_survey_answer.updated_at keeps ON UPDATE CURRENT_TIMESTAMP on MySQL.'
        );
        self::assertStringNotContainsString(
            'idx_c_lp_',
            $ddl,
            'The portable index names (idx_<table>_<name>) must never leak into the MySQL DDL.'
        );

        $tablesByIndexName = $this->tablesByIndexName($statements);
        self::assertGreaterThan(
            10,
            \count(array_filter($tablesByIndexName, static fn (array $tables): bool => \count($tables) > 1)),
            'MySQL scopes index names to their table: the entities reuse the same names on many tables, and that stays.'
        );
    }

    public function testListenerDoesNotTouchTheSchemaOfMySql(): void
    {
        $em = $this->mysqlEntityManager();
        $schema = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());

        self::assertSame(0, PortableSchemaListener::adapt($schema, new MySQLPlatform()));
    }

    #[DataProvider('portablePlatforms')]
    public function testSchemaOfOtherPlatformsHasNoMySqlFragmentsAndNoSharedNames(string $driver): void
    {
        $em = $this->portableEntityManager($driver);
        $statements = $this->createSchemaSql($em);
        $platform = $em->getConnection()->getDatabasePlatform();
        $maxLength = $platform->getMaxIdentifierLength();

        $ddl = implode(";\n", $statements);
        self::assertStringNotContainsString('ON UPDATE CURRENT_TIMESTAMP', $ddl);
        self::assertStringNotContainsString('LONGTEXT', $ddl);
        self::assertStringNotContainsString('(DC2Type:string)', $ddl);
        self::assertDoesNotMatchRegularExpression('/\bDATETIME NULL\b/', $ddl);

        $tableNames = [];
        foreach ($statements as $statement) {
            if (1 === preg_match('/^CREATE TABLE "?(\w+)"? /', $statement, $matches)) {
                $tableNames[] = strtolower($matches[1]);
            }
        }
        self::assertGreaterThan(300, \count($tableNames));

        $indexNames = [];
        foreach ($statements as $statement) {
            if (1 === preg_match('/^CREATE (?:UNIQUE )?INDEX (\w+) ON /', $statement, $matches)) {
                $name = strtolower($matches[1]);
                self::assertLessThanOrEqual($maxLength, \strlen($name), $name.' is longer than the platform allows.');
                self::assertNotContains($name, $tableNames, $name.' is also a table: tables and indexes share one namespace.');
                self::assertArrayNotHasKey($name, $indexNames, $name.' is used by two indexes: they share one namespace.');
                $indexNames[$name] = true;
            }
        }
        self::assertGreaterThan(300, \count($indexNames));
        self::assertArrayHasKey(
            'idx_8a897ddb3fe509d',
            $indexNames,
            'The names Doctrine generates are unique already: they keep their name (and so the update diff stays empty).'
        );
    }

    #[DataProvider('portablePlatforms')]
    public function testMySqlColumnDefinitionsBecomePortableTypes(string $driver): void
    {
        $statements = $this->createSchemaSql($this->portableEntityManager($driver));

        $resourceNode = $this->statementFor($statements, 'resource_node');
        self::assertMatchesRegularExpression('/\btitle (TEXT|CLOB) NOT NULL\b/i', $resourceNode);

        $surveyAnswer = $this->statementFor($statements, 'c_survey_answer');
        self::assertMatchesRegularExpression('/\bcreated_at DATETIME DEFAULT CURRENT_TIMESTAMP|\bcreated_at TIMESTAMP\(0\) WITHOUT TIME ZONE DEFAULT CURRENT_TIMESTAMP/i', $surveyAnswer);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function portablePlatforms(): array
    {
        return ['PostgreSQL' => ['pdo_pgsql'], 'SQLite' => ['pdo_sqlite']];
    }

    /**
     * MySQL/MariaDB compare "Admin" and "admin" as equal, in "=", LIKE and UNIQUE: PostgreSQL gets the same with
     * CITEXT, on exactly the identity columns the listener names (a duplicate account differing by case, or a course
     * code found with another case, would be a bug there).
     */
    public function testIdentityColumnsAreCitextOnPostgreSql(): void
    {
        $statements = $this->createSchemaSql($this->portableEntityManager('pdo_pgsql'));

        foreach (PortableSchemaListener::CASE_INSENSITIVE_COLUMNS as $table => $columns) {
            $ddl = $this->statementFor($statements, $table);
            foreach ($columns as $column) {
                self::assertMatchesRegularExpression('/[ (,]'.$column.' CITEXT\b/', $ddl, $table.'.'.$column.' must be CITEXT.');
            }
        }

        // Independent of the constant: the columns whose duplicates by case are an impersonation or a wrong lookup.
        foreach ([['user', 'username'], ['user', 'email'], ['user', 'username_canonical'], ['user', 'email_canonical'], ['course', 'code'], ['course_category', 'code'], ['session', 'title'], ['access_url', 'url'], ['extra_field', 'variable'], ['course', 'visual_code'], ['course_request', 'code'], ['user', 'official_code']] as [$table, $column]) {
            self::assertMatchesRegularExpression('/[ (,]'.$column.' CITEXT\b/', $this->statementFor($statements, $table), $table.'.'.$column);
        }

        $user = $this->statementFor($statements, 'user');
        self::assertStringNotContainsString('api_token CITEXT', $user, 'A token is case-sensitive: it stays a plain string.');
        self::assertMatchesRegularExpression('/\bfirstname VARCHAR\(\d+\)/', $user);
        self::assertStringContainsString('CREATE UNIQUE INDEX', implode(';', $statements));
    }

    public function testIdentityColumnsAreNoCaseOnSqlite(): void
    {
        $statements = $this->createSchemaSql($this->portableEntityManager('pdo_sqlite'));

        foreach (PortableSchemaListener::CASE_INSENSITIVE_COLUMNS as $table => $columns) {
            $ddl = $this->statementFor($statements, $table);
            foreach ($columns as $column) {
                self::assertMatchesRegularExpression('/[ (,"]'.$column.'"? [A-Z]+(\(\d+\))? [^,]*COLLATE "?NOCASE"?/i', $ddl, $table.'.'.$column.' must collate NOCASE.');
            }
        }

        foreach ([['user', 'username'], ['user', 'email'], ['course', 'code']] as [$table, $column]) {
            self::assertMatchesRegularExpression('/[ (,"]'.$column.'"? [^,]*COLLATE "?NOCASE"?/i', $this->statementFor($statements, $table), $table.'.'.$column);
        }

        self::assertStringNotContainsString('CITEXT', implode(';', $statements));
        self::assertDoesNotMatchRegularExpression('/api_token [^,]*NOCASE/i', $this->statementFor($statements, 'user'));
    }

    public function testMySqlDdlHasNoCaseInsensitiveColumnTypes(): void
    {
        $ddl = implode(";\n", $this->createSchemaSql($this->mysqlEntityManager()));

        self::assertStringNotContainsString('CITEXT', $ddl);
        self::assertStringNotContainsString('NOCASE', $ddl);
    }

    public function testPortableIndexNameIsPrefixedAndShortenedDeterministically(): void
    {
        self::assertSame('idx_c_lp_session_id', PortableSchemaListener::portableIndexName('c_lp', 'session_id', 63));

        $table = 'c_quiz_question_rel_category_with_a_very_long_table_name';
        $first = PortableSchemaListener::portableIndexName($table, 'question_id_first', 63);
        $second = PortableSchemaListener::portableIndexName($table, 'question_id_second', 63);

        self::assertSame(63, \strlen($first));
        self::assertNotSame($first, $second, 'The hash keeps two long names that start alike apart.');
        self::assertSame($first, PortableSchemaListener::portableIndexName($table, 'question_id_first', 63));
        self::assertLessThanOrEqual(30, \strlen(PortableSchemaListener::portableIndexName($table, 'question_id_first', 30)));
    }

    public function testListenerIsRegisteredOnTheSchemaGeneration(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        $listeners = $em->getEventManager()->getListeners(ToolEvents::postGenerateSchema);
        $classes = array_map(static fn (object $listener): string => $listener::class, $listeners);

        self::assertContains(PortableSchemaListener::class, $classes);
    }

    /**
     * The MySQL schema comes from the application's entity manager WITHOUT the session handler schema listener:
     * its check creates (and drops) a real table through the connection. That DDL commits implicitly and ends the
     * test transaction of DAMA, so every later test of the run fails with "SAVEPOINT DAMA_TEST does not exist".
     */
    private function mysqlEntityManager(): EntityManagerInterface
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(MySQLPlatform::class, $em->getConnection()->getDatabasePlatform());

        $events = $em->getEventManager();
        foreach ($events->getListeners(ToolEvents::postGenerateSchema) as $listener) {
            if ($listener instanceof PdoSessionHandlerSchemaListener) {
                $events->removeEventListener(ToolEvents::postGenerateSchema, $listener);
            }
        }

        return $em;
    }

    /**
     * An entity manager whose platform is PostgreSQL or SQLite, built from the application's mapping,
     * with nothing but the listener under test: the DDL needs no server.
     */
    private function portableEntityManager(string $driver): EntityManagerInterface
    {
        self::bootKernel();

        /** @var EntityManagerInterface $source */
        $source = self::getContainer()->get('doctrine.orm.entity_manager');

        $configuration = clone $source->getConnection()->getConfiguration();
        // No test-transaction or logging middleware: this connection is never opened.
        $configuration->setMiddlewares([]);
        $configuration->setSchemaManagerFactory('pdo_pgsql' === $driver ? new class implements SchemaManagerFactory {
            public function createSchemaManager(Connection $connection): AbstractSchemaManager
            {
                return new class($connection, $connection->getDatabasePlatform()) extends PostgreSQLSchemaManager {
                    protected function determineCurrentSchemaName(): ?string
                    {
                        return 'public';
                    }

                    public function getSchemaSearchPaths(): array
                    {
                        return ['public'];
                    }
                };
            }
        } : new DefaultSchemaManagerFactory());

        $events = new EventManager();
        $events->addEventListener(ToolEvents::postGenerateSchema, new PortableSchemaListener());

        $parameters = match ($driver) {
            'pdo_pgsql' => ['driver' => 'pdo_pgsql', 'host' => 'none', 'dbname' => 'none', 'serverVersion' => '16'],
            default => ['driver' => 'pdo_sqlite', 'memory' => true, 'serverVersion' => '3.45'],
        };
        $connection = DriverManager::getConnection($parameters, $configuration, $events);

        // The schema manager override above only matters for PostgreSQL; SQLite's own one is used there.
        return new EntityManager($connection, $source->getConfiguration(), $events);
    }

    /**
     * @return list<string>
     */
    private function createSchemaSql(EntityManagerInterface $em): array
    {
        return (new SchemaTool($em))->getCreateSchemaSql($em->getMetadataFactory()->getAllMetadata());
    }

    /**
     * @param list<string> $statements
     *
     * @return array<string, list<string>> table names that use each index name
     */
    private function tablesByIndexName(array $statements): array
    {
        $tables = [];
        foreach ($statements as $statement) {
            if (1 !== preg_match('/^CREATE TABLE (\S+) /', $statement, $table)) {
                continue;
            }
            if (preg_match_all('/(?:UNIQUE )?INDEX (\w+) \(/', $statement, $indexes) < 1) {
                continue;
            }
            foreach ($indexes[1] as $name) {
                $tables[strtolower($name)][] = $table[1];
            }
        }

        return $tables;
    }

    /**
     * @param list<string> $statements
     */
    private function statementFor(array $statements, string $table): string
    {
        foreach ($statements as $statement) {
            if (1 === preg_match('/^CREATE TABLE "?'.preg_quote($table, '/').'"? /', $statement)) {
                return $statement;
            }
        }

        self::fail('No CREATE TABLE for '.$table);
    }
}
