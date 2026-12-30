<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Dbal\OracleMiddleware;
use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerMiddleware;
use Chamilo\CoreBundle\Doctrine\Schema\PortableSchemaListener;
use Chamilo\CoreBundle\Doctrine\Schema\SessionTableSchemaListener;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\OracleSchemaManager;
use Doctrine\DBAL\Schema\PostgreSQLSchemaManager;
use Doctrine\DBAL\Schema\SchemaManagerFactory;
use Doctrine\DBAL\Schema\SQLServerSchemaManager;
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

    /**
     * SQL Server refuses a foreign key that "may cause cycles or multiple cascade paths", and a trigger on a table that
     * has a cascading key: no key cascades, and each table that a cascading key of MySQL references gets one trigger
     * that does the cascade. The oracle is the MySQL DDL of the same entities, not the generator.
     */
    public function testSqlServerHasNoCascadingKeyAndOneTriggerForEveryCascadeOfTheOtherSystems(): void
    {
        $statements = $this->createSchemaSql($this->portableEntityManager('pdo_sqlsrv'));
        $expected = array_unique(array_column($this->cascadeEdges($this->createSchemaSql($this->mysqlEntityManager())), 0));
        sort($expected);

        $triggers = [];
        foreach ($statements as $statement) {
            if (1 === preg_match('/^CREATE TRIGGER \[chamilo_cascade_(\w+)\] ON \[?(\w+)\]? INSTEAD OF DELETE AS /', $statement, $match)) {
                self::assertSame($match[1], $match[2], 'The trigger of a table is named after it.');
                self::assertStringNotContainsString("\n", $statement, 'A trigger is one line, like the other statements of a dump.');
                $triggers[] = strtolower($match[2]);
            }
        }
        sort($triggers);

        self::assertGreaterThan(50, \count($triggers));
        self::assertSame($expected, $triggers, 'One trigger for each table that a cascading key references.');
        self::assertSame(0, $this->cascadeClauseCount($statements), 'No key of SQL Server cascades: the triggers do.');
    }

    public function testSqlServerDoesNotIndexMaxColumns(): void
    {
        $statements = $this->createSchemaSql($this->portableEntityManager('pdo_sqlsrv'));

        $checked = 0;
        foreach ($statements as $statement) {
            if (1 !== preg_match('/^CREATE (?:UNIQUE )?(?:NONCLUSTERED )?INDEX \w+ ON \[?(\w+)\]? \(([^)]*)\)/', $statement, $index)) {
                continue;
            }
            $table = $this->statementFor($statements, $index[1]);
            foreach (array_map('trim', explode(',', $index[2])) as $column) {
                self::assertDoesNotMatchRegularExpression(
                    '/[ (,\[]'.preg_quote($column, '/').'\]? (?:N?VARCHAR|VARBINARY)\(MAX\)/i',
                    $table,
                    $index[1].'.'.$column.' is indexed but is a MAX column: SQL Server refuses that.'
                );
                ++$checked;
            }
        }
        self::assertGreaterThan(300, $checked);

        // The titles that used to be text keep a usable length.
        self::assertMatchesRegularExpression('/\btitle NVARCHAR\(255\)/', $this->statementFor($statements, 'session'));
        self::assertMatchesRegularExpression('/\btitle NVARCHAR\(255\)/', $this->statementFor($statements, 'plugin'));
    }

    /**
     * The SQL Server steps belong to SQL Server: PostgreSQL and SQLite keep every cascade and their text indexes,
     * and MySQL is not touched at all.
     */
    public function testSqlServerStepsDoNotChangeTheOtherPlatforms(): void
    {
        $sqlServer = $this->cascadeClauseCount($this->createSchemaSql($this->portableEntityManager('pdo_sqlsrv')));

        foreach (['pdo_pgsql', 'pdo_sqlite'] as $driver) {
            self::assertGreaterThan(
                $sqlServer,
                $this->cascadeClauseCount($this->createSchemaSql($this->portableEntityManager($driver))),
                $driver.' must keep the cascades SQL Server cannot have.'
            );
        }

        self::assertGreaterThan($sqlServer, $this->cascadeClauseCount($this->createSchemaSql($this->mysqlEntityManager())));

        $em = $this->mysqlEntityManager();
        $schema = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        self::assertSame(0, PortableSchemaListener::adapt($schema, new MySQLPlatform()));
    }

    /**
     * Oracle 12.2 and newer accept 128-byte identifiers, and DBAL cut them to 30: two tables whose names fill those 30
     * characters shared their sequence and trigger, and the second one could not get its own. Oracle also stores the
     * empty string as NULL and cannot compare a CLOB.
     */
    public function testOracleKeepsEveryIdentifierAndAdaptsTheTextColumns(): void
    {
        $statements = $this->createSchemaSql($this->portableEntityManager('oci8'));

        $sequences = [];
        foreach ($statements as $statement) {
            if (1 === preg_match('/^CREATE SEQUENCE (\w+) /', $statement, $match)) {
                $sequences[] = $match[1];
            }
        }
        self::assertGreaterThan(300, \count($sequences));
        self::assertSame($sequences, array_values(array_unique($sequences)), 'Two tables must not share a sequence.');
        self::assertContains('C_PEER_AUTOGROUP_REL_ASSIGNMENT_SEQ', $sequences, 'The name of a 31-character table is not cut.');
        self::assertContains('C_PEER_ASSESSMENT_REL_ASSIGNMENT_SEQ', $sequences);

        // A title is a VARCHAR2 that can be compared, a description stays a CLOB, and a text that cannot hold the empty
        // string (Oracle makes it NULL) is nullable.
        $course = $this->statementFor($statements, 'course');
        self::assertMatchesRegularExpression('/\btitle VARCHAR2\(4000\)/', $course);
        self::assertDoesNotMatchRegularExpression('/\bdescription CLOB[^,]* NOT NULL/', $this->statementFor($statements, 'access_url'));
        self::assertMatchesRegularExpression('/\bdescription CLOB/', $this->statementFor($statements, 'access_url'));

        // The columns that had to become nullable say so in their comment: the rewriter reads it to count their NULL in.
        $marked = array_filter($statements, static fn (string $statement): bool => str_starts_with($statement, 'COMMENT ON COLUMN') && str_contains($statement, "'".PortableSchemaListener::EMPTY_AS_NULL_MARK));
        self::assertGreaterThan(100, \count($marked));

        // A revision-less preview does not collide with another one: a NULL takes the row out of the unique key.
        self::assertStringContainsString(
            'CASE WHEN resource_file_id IS NOT NULL AND revision IS NOT NULL THEN revision END',
            implode("\n", $statements)
        );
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
     *
     * The listener of the application (SessionTableSchemaListener) wraps the one of Symfony and is not an instance of
     * it: both are removed, and the helper fails here, loudly, if one is left, instead of breaking the tests that run
     * after this one.
     */
    private function mysqlEntityManager(): EntityManagerInterface
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        if (!$em->getConnection()->getDatabasePlatform() instanceof MySQLPlatform) {
            self::markTestSkipped('Compares against the schema of the MySQL/MariaDB platform of the run.');
        }

        $events = $em->getEventManager();
        foreach ($events->getListeners(ToolEvents::postGenerateSchema) as $listener) {
            if ($listener instanceof PdoSessionHandlerSchemaListener || $listener instanceof SessionTableSchemaListener) {
                $events->removeEventListener(ToolEvents::postGenerateSchema, $listener);
            }
        }
        foreach ($events->getListeners(ToolEvents::postGenerateSchema) as $listener) {
            self::assertNotInstanceOf(PdoSessionHandlerSchemaListener::class, $listener);
            self::assertNotInstanceOf(SessionTableSchemaListener::class, $listener);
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
        $configuration->setMiddlewares(match ($driver) {
            'oci8' => [new OracleMiddleware()],
            'pdo_sqlsrv' => [new SqlServerMiddleware()],
            default => [],
        });
        $configuration->setSchemaManagerFactory(match ($driver) {
            'pdo_pgsql' => new class implements SchemaManagerFactory {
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
            },
            // The default one asks the server for the current database name, and nothing is connected here.
            'pdo_sqlsrv' => new class implements SchemaManagerFactory {
                public function createSchemaManager(Connection $connection): AbstractSchemaManager
                {
                    return new class($connection, $connection->getDatabasePlatform()) extends SQLServerSchemaManager {
                        public function getSchemaSearchPaths(): array
                        {
                            return ['dbo'];
                        }
                    };
                }
            },
            'oci8' => new class implements SchemaManagerFactory {
                public function createSchemaManager(Connection $connection): AbstractSchemaManager
                {
                    return new class($connection, $connection->getDatabasePlatform()) extends OracleSchemaManager {
                        public function getSchemaSearchPaths(): array
                        {
                            return ['CHAMILO'];
                        }
                    };
                }
            },
            default => new DefaultSchemaManagerFactory(),
        });

        $events = new EventManager();
        $events->addEventListener(ToolEvents::postGenerateSchema, new PortableSchemaListener());

        $parameters = match ($driver) {
            'pdo_pgsql' => ['driver' => 'pdo_pgsql', 'host' => 'none', 'dbname' => 'none', 'serverVersion' => '16'],
            'pdo_sqlsrv' => ['driver' => 'pdo_sqlsrv', 'host' => 'none', 'dbname' => 'none', 'serverVersion' => '16'],
            'oci8' => ['driver' => 'oci8', 'host' => 'none', 'dbname' => 'none', 'serverVersion' => '23'],
            default => ['driver' => 'pdo_sqlite', 'memory' => true, 'serverVersion' => '3.45'],
        };
        $connection = DriverManager::getConnection($parameters, $configuration, $events);

        // The schema manager overrides above only matter for PostgreSQL and SQL Server; SQLite's own one is used there.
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
     * The tables a delete cascades between: [referenced table, table that holds the key], one per foreign key whose
     * ON DELETE or ON UPDATE is not NO ACTION/RESTRICT, read from the generated DDL.
     *
     * @param list<string> $statements
     *
     * @return list<array{0: string, 1: string}>
     */
    private function cascadeEdges(array $statements): array
    {
        $edges = [];
        foreach ($statements as $statement) {
            if (1 !== preg_match('/^ALTER TABLE "?\[?(\w+)\]?"? ADD CONSTRAINT \w+ FOREIGN KEY .*? REFERENCES "?\[?(\w+)\]?"? \(/i', $statement, $match)) {
                continue;
            }
            if (1 === preg_match('/\bON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT)\b/i', $statement)) {
                $edges[] = [strtolower($match[2]), strtolower($match[1])];
            }
        }

        return $edges;
    }

    /**
     * How many foreign keys cascade (ON DELETE or ON UPDATE other than NO ACTION/RESTRICT). Counts the clauses
     * wherever the platform writes them: SQLite puts its foreign keys inside CREATE TABLE.
     *
     * @param list<string> $statements
     */
    private function cascadeClauseCount(array $statements): int
    {
        return preg_match_all('/\bON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT)\b/i', implode(";\n", $statements));
    }

    /**
     * @param list<string> $statements
     */
    private function statementFor(array $statements, string $table): string
    {
        foreach ($statements as $statement) {
            if (1 === preg_match('/^CREATE TABLE [\["]?'.preg_quote($table, '/').'[\]"]? /', $statement)) {
                return $statement;
            }
        }

        self::fail('No CREATE TABLE for '.$table);
    }
}
