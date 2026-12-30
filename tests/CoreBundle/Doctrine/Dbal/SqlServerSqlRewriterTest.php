<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\OracleMiddleware;
use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerMiddleware;
use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerSqlRewriter;
use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerSwappedStatement;
use Doctrine\DBAL\Driver\OCI8\Driver as Oci8Driver;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PgSqlDriver;
use Doctrine\DBAL\Driver\PDO\SQLSrv\Driver as SqlSrvDriver;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The raw SQL of the legacy code is written for MySQL/MariaDB: SQL Server (beta) has no LIMIT, no backticks and
 * a reserved table name "user". Only SQL Server gets the rewritten statement.
 */
final class SqlServerSqlRewriterTest extends TestCase
{
    private const SCHEMA_STATE = [
        'oracleClobColumns' => [],
        'oracleTableColumns' => [],
        'oracleClobPattern' => null,
        'oracleEmptyAsNull' => [],
    ];

    /**
     * @var array<string, mixed>
     */
    private array $schemaState = [];

    /**
     * The rewriter keeps what it knows of the Oracle schema in static properties, filled when the connection opens. A
     * test starts without it, and puts it back for the tests that run later on the live connection.
     */
    protected function setUp(): void
    {
        $rewriter = new ReflectionClass(SqlServerSqlRewriter::class);
        foreach (self::SCHEMA_STATE as $property => $empty) {
            $this->schemaState[$property] = $rewriter->getStaticPropertyValue($property);
            $rewriter->setStaticPropertyValue($property, $empty);
        }
    }

    protected function tearDown(): void
    {
        $rewriter = new ReflectionClass(SqlServerSqlRewriter::class);
        foreach ($this->schemaState as $property => $value) {
            $rewriter->setStaticPropertyValue($property, $value);
        }
    }

    #[DataProvider('rewrittenProvider')]
    public function testRewritesWhatSqlServerRefuses(string $sql, string $expected): void
    {
        self::assertSame($expected, SqlServerSqlRewriter::rewrite($sql));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rewrittenProvider(): iterable
    {
        yield 'limit without order' => [
            'SELECT id FROM course LIMIT 10',
            'SELECT id FROM course ORDER BY (SELECT NULL) OFFSET 0 ROWS FETCH NEXT 10 ROWS ONLY',
        ];

        yield 'limit after order' => [
            'SELECT id FROM course ORDER BY title LIMIT 10',
            'SELECT id FROM course ORDER BY title OFFSET 0 ROWS FETCH NEXT 10 ROWS ONLY',
        ];

        yield 'limit offset, count' => [
            'SELECT id FROM course ORDER BY id LIMIT 20, 10',
            'SELECT id FROM course ORDER BY id OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY',
        ];

        yield 'limit count offset' => [
            'SELECT id FROM course ORDER BY id LIMIT 10 OFFSET 20',
            'SELECT id FROM course ORDER BY id OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY',
        ];

        yield 'limit zero is an empty page, which FETCH NEXT 0 cannot ask for' => [
            'SELECT id FROM course ORDER BY id LIMIT 4, 0',
            'SELECT id FROM course ORDER BY id OFFSET 2147483647 ROWS FETCH NEXT 1 ROWS ONLY',
        ];

        yield 'a selected column that is not grouped joins the group by' => [
            'SELECT c.id, c.title, c.code FROM course c GROUP BY c.id',
            'SELECT c.id, c.title, c.code FROM course c GROUP BY c.id, c.title, c.code',
        ];

        yield 'an aggregate is not added to the group by' => [
            'SELECT c.id, COUNT(*) AS n FROM course c GROUP BY c.id',
            'SELECT c.id, COUNT(*) AS n FROM course c GROUP BY c.id',
        ];

        yield 'a select alias in the group by becomes its expression' => [
            'SELECT LOWER(c.code) AS lc, COUNT(*) AS n FROM course c GROUP BY lc',
            'SELECT LOWER(c.code) AS lc, COUNT(*) AS n FROM course c GROUP BY LOWER(c.code)',
        ];

        yield 'an ordered column that is not grouped joins the group by' => [
            'SELECT s.id, s.title FROM session s GROUP BY s.id ORDER BY s.title ASC, s.name DESC',
            'SELECT s.id, s.title FROM session s GROUP BY s.id, s.title, s.name ORDER BY s.title ASC, s.name DESC',
        ];

        yield 'the group by of a derived table and of the query around it are both completed' => [
            'SELECT a.id, a.name FROM (SELECT b.id, b.name FROM b GROUP BY b.id) a GROUP BY a.id',
            'SELECT a.id, a.name FROM (SELECT b.id, b.name FROM b GROUP BY b.id, b.name) a GROUP BY a.id, a.name',
        ];

        yield 'a subquery in the select list is not repeated in the group by' => [
            'SELECT c.id, (SELECT MAX(x) FROM t) AS m FROM course c GROUP BY c.id',
            'SELECT c.id, (SELECT MAX(x) FROM t) AS m FROM course c GROUP BY c.id',
        ];

        yield 'the escape character follows a whole concatenation' => [
            "SELECT a FROM t WHERE a LIKE '%' || ? || '%' AND b = 1",
            "SELECT a FROM t WHERE a LIKE '%' || ? || '%' ESCAPE '\\' AND b = 1",
        ];

        yield 'LIKE says its escape character, like MySQL has by default' => [
            "SELECT a FROM t WHERE a LIKE ? AND b NOT LIKE 'x\\_%' AND c LIKE ? ESCAPE '!'",
            "SELECT a FROM t WHERE a LIKE ? ESCAPE '\\' AND b NOT LIKE 'x\\_%' ESCAPE '\\' AND c LIKE ? ESCAPE '!'",
        ];

        yield 'select star grouped by its key becomes DISTINCT' => [
            'SELECT s.* FROM session s INNER JOIN a ON s.id = a.session_id WHERE a.x = ? GROUP BY s.id ORDER BY s.title ASC',
            'SELECT DISTINCT s.* FROM session s INNER JOIN a ON s.id = a.session_id WHERE a.x = ?  ORDER BY s.title ASC',
        ];

        yield 'select star with an aggregate in HAVING keeps its GROUP BY' => [
            'SELECT s.* FROM session s JOIN x ON 1=1 GROUP BY s.id HAVING COUNT(x.id) > 1',
            'SELECT s.* FROM session s JOIN x ON 1=1 GROUP BY s.id HAVING COUNT(x.id) > 1',
        ];

        yield 'the ORDER BY that DBAL adds after a quoted one is dropped' => [
            "SELECT id FROM user WHERE id >= '1' ORDER BY `id` asc ORDER BY (SELECT 0) OFFSET 1 ROWS FETCH NEXT 2 ROWS ONLY",
            "SELECT id FROM [user] WHERE id >= '1' ORDER BY [id] asc OFFSET 1 ROWS FETCH NEXT 2 ROWS ONLY",
        ];

        yield 'view used as an alias is quoted' => [
            'SELECT view.id FROM c_lp_view view WHERE view.x = 1',
            'SELECT [view].id FROM c_lp_view [view] WHERE [view].x = 1',
        ];

        yield 'CREATE VIEW keeps its keyword' => [
            'CREATE VIEW v AS SELECT 1',
            'CREATE VIEW v AS SELECT 1',
        ];

        yield 'TIMESTAMPDIFF is DATEDIFF_BIG' => [
            'SELECT TIMESTAMPDIFF(SECOND, a.x, a.y) FROM t a',
            'SELECT DATEDIFF_BIG(SECOND, a.x, a.y) FROM t a',
        ];

        yield 'a column twice in the order by is kept once' => [
            'SELECT id FROM t ORDER BY a.name, a.id DESC, a.name ASC',
            'SELECT id FROM t ORDER BY a.name, a.id DESC',
        ];

        yield 'limit with positional parameters keeps their order' => [
            'SELECT id FROM course ORDER BY id LIMIT ?, ?',
            'SELECT id FROM course ORDER BY id OFFSET ? ROWS FETCH NEXT ? ROWS ONLY',
        ];

        yield 'limit with a named parameter' => [
            'SELECT id FROM course WHERE a = :a LIMIT :max',
            'SELECT id FROM course WHERE a = :a ORDER BY (SELECT NULL) OFFSET 0 ROWS FETCH NEXT :max ROWS ONLY',
        ];

        yield 'lower case limit' => [
            'select id from course limit 1',
            'select id from course ORDER BY (SELECT NULL) OFFSET 0 ROWS FETCH NEXT 1 ROWS ONLY',
        ];

        yield 'limit in a subquery with its own order by, outer without' => [
            'SELECT * FROM (SELECT id FROM course ORDER BY id LIMIT 5) t',
            'SELECT * FROM (SELECT id FROM course ORDER BY id OFFSET 0 ROWS FETCH NEXT 5 ROWS ONLY) t',
        ];

        yield 'an order by of the outer query does not count for the subquery' => [
            'SELECT * FROM (SELECT id FROM course LIMIT 5) t ORDER BY id',
            'SELECT * FROM (SELECT id FROM course ORDER BY (SELECT NULL) OFFSET 0 ROWS FETCH NEXT 5 ROWS ONLY) t ORDER BY id',
        ];

        yield 'backtick identifiers' => [
            'SELECT `id`, `order` FROM `course` WHERE `c``d` = 1',
            'SELECT [id], [order] FROM [course] WHERE [c`d] = 1',
        ];

        yield 'user table after from' => ['SELECT * FROM user u WHERE u.id = 1', 'SELECT * FROM [user] u WHERE u.id = 1'];

        yield 'user table joined' => [
            'SELECT 1 FROM c INNER JOIN user u ON u.id = c.user_id',
            'SELECT 1 FROM c INNER JOIN [user] u ON u.id = c.user_id',
        ];

        yield 'user table in a from list' => ['SELECT 1 FROM c, user u WHERE u.id = 1', 'SELECT 1 FROM c, [user] u WHERE u.id = 1'];

        yield 'a user column is bracketed: unquoted, SQL Server reads the function USER' => [
            'SELECT user FROM c WHERE c.user = 1',
            'SELECT [user] FROM c WHERE c.[user] = 1',
        ];

        yield 'user table written user.id' => ['SELECT user.id FROM user', 'SELECT [user].id FROM [user]'];

        yield 'date function' => [
            'SELECT DATE(a.created_at) AS day FROM a GROUP BY DATE(a.created_at) ORDER BY DATE(a.created_at)',
            'SELECT CAST(a.created_at AS DATE) AS day FROM a GROUP BY CAST(a.created_at AS DATE) ORDER BY CAST(a.created_at AS DATE)',
        ];

        yield 'date function around another function' => ['SELECT DATE(COALESCE(a, b)) FROM t', 'SELECT CAST(COALESCE(a, b) AS DATE) FROM t'];

        yield 'insert and update' => [
            'INSERT INTO user (id) VALUES (1); UPDATE user SET active = 1',
            'INSERT INTO [user] (id) VALUES (1); UPDATE [user] SET active = 1',
        ];
    }

    #[DataProvider('untouchedProvider')]
    public function testLeavesTheRestAlone(string $sql): void
    {
        self::assertSame($sql, SqlServerSqlRewriter::rewrite($sql));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untouchedProvider(): iterable
    {
        yield 'a string literal' => ["SELECT 'FROM user LIMIT 1 `x`' AS t"];

        yield 'a quoted identifier' => ['SELECT "limit", [user] FROM t'];

        yield 'a comment' => ["SELECT 1 -- FROM user LIMIT 5\n FROM t"];

        yield 'sql the orm generates for sql server' => [
            'SELECT t0.id FROM [user] t0 ORDER BY t0.id OFFSET 0 ROWS FETCH NEXT 10 ROWS ONLY',
        ];

        yield 'a column named like the keyword' => ['SELECT c.limit_value, c.username FROM c'];

        yield 'a string that ends with a backslash' => ["SELECT 'C:\\' AS p FROM user_x"];

        yield 'a column or type named date' => ['SELECT a.date, CAST(x AS DATE) FROM t a'];

        yield 'a limit that is not followed by a number' => ['SELECT 1 FROM t LIMIT ALL'];
    }

    /**
     * DBAL expands named parameters into positional ones first, so "LIMIT :lim OFFSET :off" reaches the driver as
     * "LIMIT ? OFFSET ?": the rewritten OFFSET-first form takes its values in the opposite order.
     */
    #[DataProvider('swapProvider')]
    public function testReportsTheLimitPlaceholdersThatTradePlaces(string $sql, array $expectedSwaps): void
    {
        self::assertSame($expectedSwaps, SqlServerSqlRewriter::rewriteWithSwaps($sql)[1]);
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function swapProvider(): iterable
    {
        yield 'count then offset' => ['SELECT 1 FROM t ORDER BY a LIMIT ? OFFSET ?', [1]];

        yield 'placeholders before it shift the position' => ['SELECT 1 FROM t WHERE a = ? AND b = ? ORDER BY a LIMIT ? OFFSET ?', [3]];

        yield 'offset then count keeps its order' => ['SELECT 1 FROM t ORDER BY a LIMIT ?, ?', []];

        yield 'only the count is a placeholder' => ['SELECT 1 FROM t WHERE a = ? ORDER BY a LIMIT ?', []];

        yield 'a literal offset' => ['SELECT 1 FROM t ORDER BY a LIMIT ? OFFSET 10', []];

        yield 'two limits in one statement' => [
            'SELECT * FROM (SELECT a FROM t ORDER BY a LIMIT ? OFFSET ?) x WHERE b = ? ORDER BY b LIMIT ? OFFSET ?',
            [1, 4],
        ];
    }

    public function testTheSwappedStatementExchangesTheBoundValues(): void
    {
        $recorder = new class($this->createStub(Result::class)) implements Statement {
            /**
             * @var array<int|string, mixed>
             */
            public array $bound = [];

            public array $executed = [];

            public function __construct(
                private readonly Result $result
            ) {}

            public function bindValue($param, $value, $type = ParameterType::STRING)
            {
                $this->bound[$param] = $value;

                return true;
            }

            public function bindParam($param, &$variable, $type = ParameterType::STRING, $length = null)
            {
                $this->bound[$param] = $variable;

                return true;
            }

            public function execute($params = null): Result
            {
                $this->executed = $params ?? [];

                return $this->result;
            }
        };

        $statement = new SqlServerSwappedStatement($recorder, [3]);
        $statement->bindValue(1, 'a', ParameterType::STRING);
        $statement->bindValue(2, 'b', ParameterType::STRING);
        $statement->bindValue(3, 25, ParameterType::INTEGER);    // the count, first in the original SQL
        $statement->bindValue(4, 50, ParameterType::INTEGER);    // the offset

        ksort($recorder->bound);
        self::assertSame([1 => 'a', 2 => 'b', 3 => 50, 4 => 25], $recorder->bound, 'The offset now comes first.');
    }

    public function testOracleGivesTheValueOfTheGroupForAClobColumnOfAGroupedSelect(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns([
            'c_survey_question' => [['IID', false], ['SURVEY_QUESTION', true]],
            't' => [['ID', false], ['DESCRIPTION', true]],
        ]);

        try {
            self::assertSame(
                [
                    'SELECT c0_.iid AS iid_0, TO_CLOB(MIN(DBMS_LOB.SUBSTR(c0_.survey_question, 4000, 1))) AS survey_question_2 , COUNT(c1_.iid) AS sclr_3 FROM c_survey_question c0_ LEFT JOIN o c1_ ON (c1_.question_id = c0_.iid) GROUP BY c0_.iid',
                    [],
                ],
                SqlServerSqlRewriter::rewriteForOracleWithSwaps('SELECT c0_.iid AS iid_0, c0_.survey_question AS survey_question_2, COUNT(c1_.iid) AS sclr_3 FROM c_survey_question c0_ LEFT JOIN o c1_ ON (c1_.question_id = c0_.iid) GROUP BY c0_.iid'),
            );
            self::assertSame(
                ['SELECT t.id, TO_CLOB(MIN(DBMS_LOB.SUBSTR(t.description, 4000, 1))) AS description FROM t JOIN u ON u.t = t.id GROUP BY t.id', []],
                SqlServerSqlRewriter::rewriteForOracleWithSwaps('SELECT t.id, t.description FROM t JOIN u ON u.t = t.id GROUP BY t.id'),
            );
            self::assertSame(
                'SELECT t.id, MIN(t.title) FROM t GROUP BY t.id',
                SqlServerSqlRewriter::rewriteForOracleWithSwaps('SELECT t.id, MIN(t.title) FROM t GROUP BY t.id')[0],
                'A column that is not a CLOB column is left alone.',
            );
        } finally {
            SqlServerSqlRewriter::setOracleTableColumns([]);
        }
    }

    public function testOracleGroupsASelectDistinctThatHasAClobColumnInsteadOfComparingTheClob(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns([
            'course' => [['ID', false], ['TITLE', false], ['DESCRIPTION', true]],
            'language' => [['ID', false], ['ISOCODE', false]],
            'track_e_default' => [['ID', false], ['DEFAULT_VALUE', true], ['C_ID', false]],
        ]);

        try {
            self::assertSame(
                'SELECT c."ID", c."TITLE", TO_CLOB(MIN(DBMS_LOB.SUBSTR(c."DESCRIPTION", 4000, 1))) AS "DESCRIPTION", language.isocode AS course_language, c.id as real_id FROM course c INNER JOIN language language ON language.id = c.language_id WHERE c.id = ?  GROUP BY c."ID", c."TITLE", language.isocode, c.id ORDER BY c.title ASC',
                self::oracleSql('SELECT DISTINCT c.*, language.isocode AS course_language, c.id as real_id FROM course c INNER JOIN language language ON language.id = c.language_id WHERE c.id = ? ORDER BY c.title ASC')[0],
                'The star is written out, the CLOB column keeps its value per group, and the other columns are the group.',
            );
            self::assertSame(
                'SELECT DISTINCT c.title FROM course c',
                self::oracleSql('SELECT DISTINCT c.title FROM course c')[0],
                'A DISTINCT without a CLOB column is left to Oracle.',
            );
            self::assertSame(
                'SELECT COUNT(DISTINCT DBMS_LOB.SUBSTR(default_value, 4000, 1)) FROM track_e_default WHERE c_id = ?',
                self::oracleSql('SELECT COUNT(DISTINCT default_value) FROM track_e_default WHERE c_id = ?')[0],
            );
            self::assertSame(
                'SELECT * FROM track_e_default WHERE DBMS_LOB.COMPARE(UPPER(default_value), UPPER(?)) = 0',
                self::oracleSql('SELECT * FROM track_e_default WHERE default_value = ?')[0],
                'A column that is a CLOB in the schema is compared as one, whatever its name.',
            );
        } finally {
            SqlServerSqlRewriter::setOracleTableColumns([]);
        }
    }

    public function testOracleComparesAClobOfAnUpdateAndGroupsByTheQualifiedColumnOfAnOrderBy(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns([
            'c_lp_item' => [['IID', false], ['PREREQUISITE', true]],
            'ticket' => [['ID', false], ['SUBJECT', false], ['MESSAGE', true], ['SYS_LASTEDIT_DATETIME', false]],
            'category' => [['ID', false], ['SYS_LASTEDIT_DATETIME', false]],
        ]);

        try {
            self::assertSame(
                'UPDATE c_lp_item SET prerequisite = ? WHERE DBMS_LOB.COMPARE(UPPER(prerequisite), UPPER(?)) = 0',
                self::oracleSql('UPDATE c_lp_item SET prerequisite = ? WHERE prerequisite = ?')[0],
                'The table of an UPDATE tells which columns are CLOB.',
            );
            self::assertSame(
                'SELECT 1 FROM c_lp_item i WHERE i.iid = ? FOR UPDATE',
                self::oracleSql('SELECT 1 FROM c_lp_item i WHERE i.iid = ? FOR UPDATE')[0],
                'A FOR UPDATE is not the table of an UPDATE.',
            );

            $sql = self::oracleSql('SELECT DISTINCT t.*, c.id AS category_id FROM ticket t LEFT JOIN category c ON c.id = t.id ORDER BY sys_lastedit_datetime DESC')[0];
            self::assertStringContainsString('GROUP BY t."ID", t."SUBJECT", t."SYS_LASTEDIT_DATETIME", c.id', $sql);
            self::assertStringNotContainsString(', sys_lastedit_datetime ORDER', $sql, 'The unqualified name of the ORDER BY, ambiguous between the two tables, is not added to the GROUP BY.');
        } finally {
            SqlServerSqlRewriter::setOracleTableColumns([]);
        }
    }

    public function testOracleReadsWhatIsAClobFromTheTableOfTheColumn(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns([
            'session' => [['ID', false], ['TITLE', false], ['PROMOTION_ID', false], ['DESCRIPTION', true]],
            'course' => [['ID', false], ['TITLE', true]],
            'track_e_default' => [['ID', false], ['DEFAULT_VALUE', true], ['DEFAULT_EVENT_TYPE', false]],
            'track_e_attempt' => [['ID', false], ['ANSWER', true]],
            'extra_field_values' => [['ID', false], ['FIELD_VALUE', true], ['ITEM_ID', false]],
        ]);

        try {
            $oracle = static fn (string $sql): string => self::oracleSql($sql)[0];

            // "title" is a CLOB of course and a VARCHAR of session: the session title is grouped and compared as it is.
            self::assertSame(
                'SELECT s.id FROM "SESSION" s GROUP BY s.id, s.title ORDER BY s.title ASC',
                $oracle('SELECT s.id FROM session s GROUP BY s.id ORDER BY s.title ASC'),
            );
            self::assertSame('SELECT COUNT(*) FROM "SESSION" s WHERE s.title = ?', $oracle('SELECT COUNT(*) FROM session s WHERE s.title = ?'));
            // SELECT s.* ... GROUP BY s.id is written out, and the CLOB keeps the value of its group.
            self::assertSame(
                'SELECT s."ID", s."TITLE", s."PROMOTION_ID", TO_CLOB(MIN(DBMS_LOB.SUBSTR(s."DESCRIPTION", 4000, 1))) AS "DESCRIPTION" FROM "SESSION" s GROUP BY s.id, s."TITLE", s."PROMOTION_ID" ORDER BY s.title ASC',
                $oracle('SELECT s.* FROM session s GROUP BY s.id ORDER BY s.title ASC'),
            );

            self::assertSame(
                "SELECT COUNT(*) FROM track_e_default WHERE (DBMS_LOB.COMPARE(UPPER(default_value), UPPER(?)) = 0 OR DBMS_LOB.COMPARE(UPPER(default_value), UPPER('b')) = 0)",
                $oracle("SELECT COUNT(*) FROM track_e_default WHERE default_value IN (?, 'b')"),
            );
            self::assertSame(
                "SELECT COUNT(*) FROM track_e_default WHERE (DBMS_LOB.COMPARE(UPPER(default_value), UPPER('a')) <> 0 AND DBMS_LOB.COMPARE(UPPER(default_value), UPPER('b')) <> 0)",
                $oracle("SELECT COUNT(*) FROM track_e_default WHERE default_value NOT IN ('a', 'b')"),
            );
            self::assertSame(
                'SELECT COUNT(*) FROM extra_field_values WHERE DBMS_LOB.COMPARE(UPPER(field_value), UPPER(?)) < 0 AND item_id = 1',
                $oracle('SELECT COUNT(*) FROM extra_field_values WHERE field_value < ? AND item_id = 1'),
            );
            self::assertSame(
                "SELECT COUNT(*) FROM extra_field_values WHERE DBMS_LOB.COMPARE(UPPER(field_value), UPPER('a')) >= 0",
                $oracle("SELECT COUNT(*) FROM extra_field_values WHERE field_value >= 'a'"),
            );
            self::assertSame(
                'SELECT COUNT(CASE WHEN t0_.answer IS NOT NULL THEN 1 END) FROM track_e_attempt t0_',
                $oracle('SELECT COUNT(t0_.answer) FROM track_e_attempt t0_'),
            );
            self::assertSame(
                'SELECT COUNT(*) FROM extra_field_values ufv GROUP BY DBMS_LOB.SUBSTR(ufv.field_value, 4000, 1)',
                $oracle('SELECT COUNT(*) FROM extra_field_values ufv GROUP BY ufv.field_value'),
            );
        } finally {
            SqlServerSqlRewriter::setOracleTableColumns([]);
        }
    }

    public function testDateFormatBecomesToCharOnOracleAndFormatOnSqlServer(): void
    {
        $sql = "SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS d FROM t";
        self::assertSame("SELECT TO_CHAR(created_at, 'YYYY-MM-DD HH24:MI:SS') AS d FROM t", SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0]);
        self::assertSame("SELECT FORMAT(created_at, 'yyyy-MM-dd HH:mm:ss') AS d FROM t", SqlServerSqlRewriter::rewrite($sql));
        self::assertSame("SELECT DATE_FORMAT(x, '%Q') FROM t", SqlServerSqlRewriter::rewrite("SELECT DATE_FORMAT(x, '%Q') FROM t"), 'A code that is not known leaves the call alone.');
    }

    public function testOracleRewritesALongTextColumnInsideTheNullTest(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns(['track_e_default' => [['DEFAULT_ID', false], ['DEFAULT_VALUE', true]]]);
        SqlServerSqlRewriter::setOracleEmptyAsNullColumns(['track_e_default' => ['default_value']]);

        self::assertSame(
            "SELECT COUNT(*) FROM track_e_default WHERE (default_value IS NULL OR DBMS_LOB.COMPARE(UPPER(default_value), UPPER('a')) <> 0)",
            SqlServerSqlRewriter::rewriteForOracleWithSwaps("SELECT COUNT(*) FROM track_e_default WHERE default_value <> 'a'")[0],
        );
    }

    public function testOracleCountsTheNullOfAColumnThatHoldsAnEmptyStringInANotEqualComparison(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns([
            'track_e_exercises' => [['EXE_ID', false], ['STATUS', false], ['SCORE', false]],
            'user' => [['ID', false], ['STATUS', false], ['EMAIL', false]],
        ]);
        SqlServerSqlRewriter::setOracleEmptyAsNullColumns(['track_e_exercises' => ['status']]);

        try {
            $oracle = static fn (string $sql): string => SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0];

            self::assertSame(
                "SELECT COUNT(*) FROM track_e_exercises t0_ WHERE (t0_.status IS NULL OR t0_.status <> 'incomplete') AND t0_.score = 1",
                $oracle("SELECT COUNT(*) FROM track_e_exercises t0_ WHERE t0_.status <> 'incomplete' AND t0_.score = 1"),
            );
            self::assertSame(
                'SELECT COUNT(*) FROM track_e_exercises WHERE (status IS NULL OR status != ?) AND score > 1',
                $oracle('SELECT COUNT(*) FROM track_e_exercises WHERE status != ? AND score > 1'),
            );
            self::assertSame(
                "SELECT COUNT(*) FROM track_e_exercises te WHERE (te.status IS NULL OR te.status NOT IN ('a', 'b')) OR te.score <> 3",
                $oracle("SELECT COUNT(*) FROM track_e_exercises te WHERE te.status NOT IN ('a', 'b') OR te.score <> 3"),
            );
            // A bound '' is NULL too: an equal status has to find it, and an assignment stays an assignment.
            self::assertSame(
                'SELECT COUNT(*) FROM track_e_exercises t0_ WHERE NVL(t0_.status, CHR(1)) = NVL(?, CHR(1))',
                $oracle('SELECT COUNT(*) FROM track_e_exercises t0_ WHERE t0_.status = ?'),
            );
            self::assertSame(
                'UPDATE track_e_exercises SET status = ? WHERE exe_id = ?',
                $oracle('UPDATE track_e_exercises SET status = ? WHERE exe_id = ?'),
            );

            // The column of another table that is called the same, a number, and a column on the right are left alone.
            self::assertSame("SELECT COUNT(*) FROM \"USER\" u WHERE u.status <> 'x'", $oracle("SELECT COUNT(*) FROM user u WHERE u.status <> 'x'"));
            self::assertSame('SELECT COUNT(*) FROM track_e_exercises te WHERE te.score <> 3', $oracle('SELECT COUNT(*) FROM track_e_exercises te WHERE te.score <> 3'));
            self::assertSame(
                'SELECT COUNT(*) FROM track_e_exercises te INNER JOIN "USER" u ON te.exe_id = u.id WHERE te.status <> u.email',
                $oracle('SELECT COUNT(*) FROM track_e_exercises te INNER JOIN user u ON te.exe_id = u.id WHERE te.status <> u.email'),
            );
        } finally {
            SqlServerSqlRewriter::setOracleTableColumns([]);
            SqlServerSqlRewriter::setOracleEmptyAsNullColumns([]);
        }
    }

    public function testANamedParameterUsedTwiceBecomesOnePositionalParameterPerUse(): void
    {
        [$sql, $names] = SqlServerSqlRewriter::expandRepeatedNamedParameters("SELECT 1 FROM t WHERE a = :courseId AND b = ':x' AND c = :courseId -- :c\n AND d = :sid");

        self::assertSame("SELECT 1 FROM t WHERE a = ? AND b = ':x' AND c = ? -- :c\n AND d = ?", $sql);
        self::assertSame(['courseId', 'courseId', 'sid'], $names);

        $unchanged = 'SELECT 1 FROM t WHERE a = :a AND b = :b';
        self::assertSame([$unchanged, []], SqlServerSqlRewriter::expandRepeatedNamedParameters($unchanged), 'Names used once are left to the driver.');
        self::assertSame(['SELECT 1 FROM t WHERE a = ?', []], SqlServerSqlRewriter::expandRepeatedNamedParameters('SELECT 1 FROM t WHERE a = ?'));
    }

    public function testOracleReadsTheFirstCharactersOfAClobInAMinMaxOrCoalesce(): void
    {
        SqlServerSqlRewriter::setOracleTableColumns([
            'extra_field_values' => [['ID', false], ['ITEM_ID', false], ['FIELD_VALUE', true]],
            'user' => [['ID', false], ['EMAIL', false]],
            'course' => [['ID', false], ['TITLE', false], ['DESCRIPTION', true]],
        ]);

        try {
            self::assertSame(
                'SELECT u.id FROM "USER" u ORDER BY (SELECT MIN(DBMS_LOB.SUBSTR(xs.field_value, 4000, 1)) FROM extra_field_values xs WHERE xs.item_id = u.id) DESC',
                self::oracleSql('SELECT u.id FROM user u ORDER BY (SELECT MIN(xs.field_value) FROM extra_field_values xs WHERE xs.item_id = u.id) DESC')[0],
            );
            self::assertSame(
                "SELECT TRIM(COALESCE(DBMS_LOB.SUBSTR(e.field_value, 4000, 1), '')) AS v FROM extra_field_values e",
                self::oracleSql("SELECT TRIM(COALESCE(e.field_value, '')) AS v FROM extra_field_values e")[0],
            );
            // Two stars with the same column: the row has the value of the later one (MySQL), and the name once.
            $sql = self::oracleSql('SELECT DISTINCT user.*, course.* FROM user user INNER JOIN course course ON course.id = user.id')[0];
            self::assertSame(1, substr_count(explode(' FROM ', $sql)[0], '"ID"'), $sql);
            self::assertStringContainsString('course."ID"', $sql);
            self::assertStringNotContainsString('"USER"."ID"', $sql);
        } finally {
            SqlServerSqlRewriter::setOracleTableColumns([]);
        }
    }

    public function testOracleSortsANullTheWayMysqlDoes(): void
    {
        $oracle = static fn (string $sql): string => SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0];

        self::assertSame(
            'SELECT a FROM t ORDER BY a NULLS FIRST, b DESC NULLS LAST, c ASC NULLS FIRST',
            $oracle('SELECT a FROM t ORDER BY a, b DESC, c ASC'),
            'A NULL is the smallest value: first when ascending, last when descending.',
        );
        self::assertSame(
            'SELECT a FROM t WHERE x IN (SELECT y FROM u ORDER BY y NULLS FIRST) ORDER BY a DESC NULLS LAST',
            $oracle('SELECT a FROM t WHERE x IN (SELECT y FROM u ORDER BY y) ORDER BY a DESC'),
            'The ORDER BY of a subquery is changed too.',
        );
        self::assertSame('SELECT a FROM t ORDER BY a NULLS LAST', $oracle('SELECT a FROM t ORDER BY a NULLS LAST'), 'A query that states its own order is left alone.');
        self::assertSame(
            'SELECT a FROM t ORDER BY a DESC NULLS LAST OFFSET 6 ROWS FETCH NEXT 1 ROWS ONLY',
            $oracle('SELECT a FROM t ORDER BY a DESC LIMIT 6, 1'),
            'The paging clause is not part of the last item.',
        );
    }

    public function testOracleCutsACastToDateToTheDay(): void
    {
        $oracle = static fn (string $sql): string => SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0];

        self::assertSame(
            'SELECT DISTINCT TRUNC(CAST(a.login_date AS DATE)) AS d FROM t a GROUP BY TRUNC(CAST(a.login_date AS DATE))',
            $oracle('SELECT DISTINCT CAST(a.login_date AS DATE) AS d FROM t a GROUP BY CAST(a.login_date AS DATE)'),
        );
        self::assertSame('SELECT CAST(a.n AS VARCHAR(10)) FROM t a', $oracle('SELECT CAST(a.n AS VARCHAR(10)) FROM t a'), 'Only the cast to DATE.');
        self::assertSame(
            'SELECT ROUND((CAST(a.t2 AS DATE) - CAST(a.t1 AS DATE)) * 86400) FROM t a',
            $oracle('SELECT ROUND((CAST(a.t2 AS DATE) - CAST(a.t1 AS DATE)) * 86400) FROM t a'),
            'The difference of two dates keeps the time.',
        );
    }

    public function testOracleReadsTheEmptyStringOfAnInListAsTheNullTest(): void
    {
        $oracle = static fn (string $sql): string => SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0];

        self::assertSame(
            "SELECT 1 FROM t e WHERE e.quiz = ? AND (e.status IS NULL OR e.status IN ('completed')) AND x = 1",
            $oracle("SELECT 1 FROM t e WHERE e.quiz = ? AND e.status IN ('', 'completed') AND x = 1"),
        );
        self::assertSame(
            "SELECT 1 FROM t WHERE (status IS NOT NULL AND status NOT IN ('incomplete')) OR z IN (1, 2)",
            $oracle("SELECT 1 FROM t WHERE status NOT IN ('', 'incomplete') OR z IN (1, 2)"),
        );
        self::assertSame('SELECT 1 FROM t WHERE (status IS NULL)', $oracle("SELECT 1 FROM t WHERE status IN ('')"));
        self::assertSame("SELECT 1 FROM t WHERE status IN ('a', 'b')", $oracle("SELECT 1 FROM t WHERE status IN ('a', 'b')"), 'A list without the empty string is left alone.');
    }

    public function testALimitOnASelectDistinctOrdersByTheFirstColumn(): void
    {
        self::assertSame(
            'SELECT DISTINCT friend_user_id AS boss_id FROM user_rel_user WHERE user_id = 1 ORDER BY 1 OFFSET 0 ROWS FETCH NEXT 1 ROWS ONLY',
            SqlServerSqlRewriter::rewrite('SELECT DISTINCT friend_user_id AS boss_id FROM user_rel_user WHERE user_id = 1 LIMIT 1'),
        );
        self::assertSame(
            'SELECT id FROM t ORDER BY (SELECT NULL) OFFSET 0 ROWS FETCH NEXT 5 ROWS ONLY',
            SqlServerSqlRewriter::rewrite('SELECT id FROM t LIMIT 5'),
        );
    }

    public function testOracleQuotesLevelAsAColumnName(): void
    {
        self::assertSame('UPDATE c_quiz_question SET "LEVEL" = ? WHERE iid = ?', SqlServerSqlRewriter::rewriteForOracleWithSwaps('UPDATE c_quiz_question SET level = ? WHERE iid = ?')[0]);
    }

    #[DataProvider('oracleProvider')]
    public function testRewritesForOracle(string $sql, string $expected, array $swaps = []): void
    {
        // The NULLS FIRST / NULLS LAST of an ORDER BY is pinned by testOracleSortsANullTheWayMysqlDoes().
        [$actual, $actualSwaps] = SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql);
        self::assertSame([$expected, $swaps], [self::withoutNullOrder($actual), $actualSwaps]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: list<int>}>
     */
    public static function oracleProvider(): iterable
    {
        yield 'limit needs no order by' => ['SELECT id FROM course LIMIT 10', 'SELECT id FROM course OFFSET 0 ROWS FETCH NEXT 10 ROWS ONLY'];

        yield 'offset, count' => ['SELECT id FROM course ORDER BY id LIMIT 20, 10', 'SELECT id FROM course ORDER BY id OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY'];

        yield 'positional count and offset trade places' => [
            'SELECT id FROM course ORDER BY id LIMIT ? OFFSET ?',
            'SELECT id FROM course ORDER BY id OFFSET ? ROWS FETCH NEXT ? ROWS ONLY',
            [1],
        ];

        yield 'backticks are quoted in upper case' => ['SELECT `id`, `order` FROM `course`', 'SELECT "ID", "ORDER" FROM "COURSE"'];

        yield 'user table' => ['SELECT * FROM user u WHERE u.id = 1', 'SELECT * FROM "USER" u WHERE u.id = 1'];

        yield 'date function' => ['SELECT DATE(a.created_at) FROM a', 'SELECT TRUNC(a.created_at) FROM a'];

        yield 'a reserved column after its alias' => [
            'SELECT rf.id AS file_id, MAX(rf.size) AS file_size FROM resource_file rf WHERE rf.size IS NOT NULL',
            'SELECT rf.id AS file_id, MAX(rf."SIZE") AS file_size FROM resource_file rf WHERE rf."SIZE" IS NOT NULL',
        ];

        yield 'the text of a quiz question is sorted as a LOB, bare or qualified' => [
            'SELECT s0_.iid AS id_0 FROM c_quiz_question s0_ WHERE s0_.iid IN (1, 2) ORDER BY s0_.question ASC, s0_.iid ASC',
            'SELECT s0_.iid AS id_0 FROM c_quiz_question s0_ WHERE s0_.iid IN (1, 2) ORDER BY DBMS_LOB.SUBSTR(s0_.question, 4000, 1) ASC, s0_.iid ASC',
        ];

        yield 'a table alias named question is not the column' => [
            'SELECT question.iid FROM c_quiz_question question JOIN c_quiz_rel_question r ON r.question_id = question.iid ORDER BY question.iid',
            'SELECT question.iid FROM c_quiz_question question JOIN c_quiz_rel_question r ON r.question_id = question.iid ORDER BY question.iid',
        ];

        yield 'the column named comment is the quoted one of the schema, the COMMENT ON statement is left alone' => [
            "SELECT t.comment AS comment FROM gradebook_comment t WHERE comment LIKE 'a' ORDER BY comment",
            "SELECT t.\"COMMENT\" AS \"COMMENT\" FROM gradebook_comment t WHERE \"COMMENT\" LIKE 'a' ESCAPE '\\' ORDER BY \"COMMENT\"",
        ];

        yield 'COMMENT ON is not a column' => ["COMMENT ON COLUMN t.x IS 'y'", "COMMENT ON COLUMN t.x IS 'y'"];

        yield 'a package function is not a column' => ['SELECT DBMS_LOB.SUBSTR(a.b, 10, 1) FROM a', 'SELECT DBMS_LOB.SUBSTR(a.b, 10, 1) FROM a'];

        yield 'no AS before the alias of a table' => [
            'SELECT c.id FROM course AS c, session AS s INNER JOIN course_rel_user AS cru ON cru.c_id = c.id',
            'SELECT c.id FROM course c, "SESSION" s INNER JOIN course_rel_user cru ON cru.c_id = c.id',
        ];

        yield 'no AS before the alias of a derived table' => [
            'SELECT t.n FROM (SELECT COUNT(*) AS n FROM a) AS t INNER JOIN (SELECT id FROM b) AS u ON u.id = t.n',
            'SELECT t.n FROM (SELECT COUNT(*) AS n FROM a) t INNER JOIN (SELECT id FROM b) u ON u.id = t.n',
        ];

        yield 'the AS of a column alias, a cast and a CTE stay' => [
            'WITH w AS (SELECT CAST(a.x AS INT) AS y FROM a) SELECT w.y AS z FROM w',
            'WITH w AS (SELECT CAST(a.x AS INT) AS y FROM a) SELECT w.y AS z FROM w',
        ];

        yield 'a name quoted by hand in lower case is the upper case name of the schema' => [
            'SELECT p.user_id AS "recipient" FROM c_dropbox_person p LEFT JOIN "user" u ON u.id = p.user_id',
            'SELECT p.user_id AS "RECIPIENT" FROM c_dropbox_person p LEFT JOIN "USER" u ON u.id = p.user_id',
        ];

        yield 'a mixed case name quoted by hand is left as it is' => ['SELECT a.id AS "userName" FROM a', 'SELECT a.id AS "userName" FROM a'];

        yield 'compared with the empty string, a value is empty when it is NULL' => [
            "SELECT a.id FROM a WHERE a.title <> '' AND a.note = '' AND a.x != '' AND a.n <= 3 AND a.m >= 2",
            'SELECT a.id FROM a WHERE a.title IS NOT NULL AND a.note IS NULL AND a.x IS NOT NULL AND a.n <= 3 AND a.m >= 2',
        ];

        yield 'an assignment of the empty string is left as it is' => [
            "UPDATE a SET a.note = '', a.other = 1 WHERE a.title = ''",
            "UPDATE a SET a.note = '', a.other = 1 WHERE a.title IS NULL",
        ];

        yield 'a comparison in a subquery of a SET is a comparison' => [
            "UPDATE a SET a.n = (SELECT COUNT(*) FROM b WHERE b.t <> '') WHERE a.id = 1",
            'UPDATE a SET a.n = (SELECT COUNT(*) FROM b WHERE b.t IS NOT NULL) WHERE a.id = 1',
        ];

        yield 'another string is not the empty string' => ["SELECT a FROM t WHERE t.a = 'x' AND t.b <> ' '", "SELECT a FROM t WHERE t.a = 'x' AND t.b <> ' '"];

        yield 'a CLOB column is compared as a LOB, on the upper case of both sides' => [
            'SELECT e0_.item_id FROM extra_field_values e0_ WHERE e0_.field_value = ? AND e0_.field_id = 3',
            'SELECT e0_.item_id FROM extra_field_values e0_ WHERE DBMS_LOB.COMPARE(UPPER(e0_.field_value), UPPER(?)) = 0 AND e0_.field_id = 3',
        ];

        yield 'a CLOB column compared with a value, a named parameter or another CLOB column' => [
            "WHERE v.field_value <> '1' AND v.field_value != :x AND v.field_value = o.option_value",
            "WHERE DBMS_LOB.COMPARE(UPPER(v.field_value), UPPER('1')) <> 0 AND DBMS_LOB.COMPARE(UPPER(v.field_value), UPPER(:x)) <> 0 AND DBMS_LOB.COMPARE(UPPER(v.field_value), UPPER(o.option_value)) = 0",
        ];

        yield 'a CLOB column without an alias, in a join condition' => [
            'SELECT 1 FROM a JOIN o ON field_value = o.option_value',
            'SELECT 1 FROM a JOIN o ON DBMS_LOB.COMPARE(UPPER(field_value), UPPER(o.option_value)) = 0',
        ];

        yield 'a sort on a CLOB column uses its first 4000 characters, only in the ORDER BY' => [
            'SELECT e0_.field_value FROM extra_field_values e0_ ORDER BY e0_.field_value ASC, e0_.id DESC',
            'SELECT e0_.field_value FROM extra_field_values e0_ ORDER BY DBMS_LOB.SUBSTR(e0_.field_value, 4000, 1) ASC, e0_.id DESC',
        ];

        yield 'a sort inside a subquery does not end with the one of the outer query' => [
            'SELECT a FROM (SELECT x.field_value a FROM t x ORDER BY x.field_value) q ORDER BY q.a',
            'SELECT a FROM (SELECT x.field_value a FROM t x ORDER BY DBMS_LOB.SUBSTR(x.field_value, 4000, 1)) q ORDER BY q.a',
        ];

        yield 'an assignment, an expression and another column are left as they are, and an order comparison is rewritten' => [
            "UPDATE v SET v.field_value = ? WHERE v.id = 1 AND LOWER(v.field_value) = ? AND v.field_value >= 'a' AND v.value = ?",
            "UPDATE v SET v.field_value = ? WHERE v.id = 1 AND LOWER(v.field_value) = ? AND DBMS_LOB.COMPARE(UPPER(v.field_value), UPPER('a')) >= 0 AND v.value = ?",
        ];

        yield 'a statement whose only mark is a name quoted by hand in lower case is still rewritten' => [
            'INSERT INTO "c_quiz" ("iid", "title") VALUES (?, ?)',
            'INSERT INTO "C_QUIZ" ("IID", "TITLE") VALUES (?, ?)',
        ];

        yield 'a column named user is quoted, the function USER() and the table are not mistaken for it' => [
            'SELECT DISTINCT user FROM c_survey_answer WHERE survey_id = ? AND user <> ? ORDER BY user',
            'SELECT DISTINCT "USER" FROM c_survey_answer WHERE survey_id = ? AND "USER" <> ? ORDER BY "USER"',
        ];

        yield 'an alias in mixed case is quoted where it is declared and wherever it is used again' => [
            'SELECT s.session_id AS sessionId, COALESCE(m.timeSeconds, 0) AS timeSeconds FROM (SELECT SUM(x) AS timeSeconds FROM t) m INNER JOIN s ON s.id = m.id ORDER BY sessionId',
            'SELECT s.session_id AS "sessionId", COALESCE(m."timeSeconds", 0) AS "timeSeconds" FROM (SELECT SUM(x) AS "timeSeconds" FROM t) m INNER JOIN s ON s.id = m.id ORDER BY "sessionId"',
        ];

        yield 'an alias in one case, the type of a CAST and a string are not quoted' => [
            "SELECT id AS code, CAST(x AS Date) AS day, 'AS sessionId' AS note FROM t",
            "SELECT id AS code, TRUNC(CAST(x AS Date)) AS day, 'AS sessionId' AS note FROM t",
        ];

        yield 'a reserved word as the alias of a column is quoted where it is declared and where it stands alone' => [
            'SELECT rl.id, rl.created_at AS date, audit.size AS size FROM rl ORDER BY date DESC, size ASC',
            'SELECT rl.id, rl.created_at AS "date", audit."SIZE" AS "size" FROM rl ORDER BY "date" DESC, "size" ASC',
        ];

        yield 'session as the alias of a column is quoted, the table of that name is not mistaken for it' => [
            'SELECT s.title AS session FROM session s WHERE s.id = ? ORDER BY session',
            'SELECT s.title AS "session" FROM "SESSION" s WHERE s.id = ? ORDER BY "session"',
        ];

        yield 'the word of such an alias is not quoted as a call, a literal or the type of a cast' => [
            "SELECT x.d AS date, date(x.y) AS day, CAST(z AS date) AS z FROM t x WHERE x.d > date '2024-01-01'",
            "SELECT x.d AS \"date\", TRUNC(x.y) AS day, TRUNC(CAST(z AS date)) AS z FROM t x WHERE x.d > date '2024-01-01'",
        ];

        yield 'a reserved word as the alias of a table is renamed, where it is declared and where it qualifies' => [
            'SELECT DISTINCT resource.iid FROM c_quiz resource INNER JOIN resource_link ON resource_link.resource_node_id = resource.resource_node_id',
            'SELECT DISTINCT resource_.iid FROM c_quiz resource_ INNER JOIN resource_link ON resource_link.resource_node_id = resource_.resource_node_id',
        ];

        yield 'more than one reserved alias, in an update and a join' => [
            'SELECT audit.id, file.id FROM track_e_default audit LEFT JOIN course_file file ON file.cid = audit.cid',
            'SELECT audit_.id, file_.id FROM track_e_default audit_ LEFT JOIN course_file file_ ON file_.cid = audit_.cid',
        ];

        yield 'a table with a reserved name, a keyword after the table and a function are not aliases' => [
            'SELECT 1 FROM resource WHERE resource.id = 1 AND x IN (SELECT 1 FROM t ORDER BY id) AND f(access.id) = 1',
            'SELECT 1 FROM resource WHERE resource.id = 1 AND x IN (SELECT 1 FROM t ORDER BY id) AND f(access.id) = 1',
        ];

        yield 'insert into keeps its table' => ['INSERT INTO course (id) VALUES (1)', 'INSERT INTO course (id) VALUES (1)'];
    }

    /**
     * @return array{0: string, 1: list<int>} the SQL for Oracle without the NULLS FIRST / NULLS LAST of its ORDER BY
     */
    private static function oracleSql(string $sql): array
    {
        [$actual, $swaps] = SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql);

        return [self::withoutNullOrder($actual), $swaps];
    }

    private static function withoutNullOrder(string $sql): string
    {
        return (string) preg_replace('/ NULLS (?:FIRST|LAST)/', '', $sql);
    }

    public function testStatementsWithoutKeywordsAreReturnedUnchanged(): void
    {
        $sql = 'SELECT t0.id FROM course t0 WHERE t0.id = ?';

        self::assertSame($sql, SqlServerSqlRewriter::rewrite($sql));
    }

    public function testOnlyTheSqlServerDriverIsWrapped(): void
    {
        $middleware = new SqlServerMiddleware();

        $mysql = new MySqlDriver();
        $postgres = new PgSqlDriver();
        self::assertSame($mysql, $middleware->wrap($mysql), 'MySQL/MariaDB keeps the SQL it was given.');
        self::assertSame($postgres, $middleware->wrap($postgres));

        $oracleMiddleware = new OracleMiddleware();
        self::assertSame($mysql, $oracleMiddleware->wrap($mysql), 'MySQL/MariaDB keeps the SQL it was given.');
        self::assertSame($postgres, $oracleMiddleware->wrap($postgres));
        $oracle = new Oci8Driver();
        self::assertNotSame($oracle, $oracleMiddleware->wrap($oracle));

        $sqlServer = new SqlSrvDriver();
        self::assertNotSame($sqlServer, $middleware->wrap($sqlServer));
    }

    public function testOracleQuotesDateWhereItIsAColumnAndNotWhereItIsAType(): void
    {
        [$insert] = SqlServerSqlRewriter::rewriteForOracleWithSwaps('INSERT INTO legal (date, content) VALUES (?, ?)');
        self::assertSame('INSERT INTO legal ("DATE", content) VALUES (?, ?)', $insert);

        [$select] = SqlServerSqlRewriter::rewriteForOracleWithSwaps("SELECT CAST(x AS DATE), DATE '2020-01-01' FROM t");
        self::assertStringContainsString('CAST(x AS DATE)', $select);
        self::assertStringContainsString("DATE '2020-01-01'", $select);
        self::assertStringNotContainsString('"DATE"', $select);
    }

    public function testOracleComputesTheSecondsBetweenTwoDatesWhereMySqlHasTimestampDiff(): void
    {
        [$sql] = SqlServerSqlRewriter::rewriteForOracleWithSwaps(
            'SELECT SUM(LEAST(GREATEST(TIMESTAMPDIFF(SECOND, login_date, COALESCE(logout_date, login_date)), 0), 600)) FROM t WHERE id = ?'
        );
        self::assertStringContainsString(
            'ROUND((CAST(COALESCE(logout_date, login_date) AS DATE) - CAST(login_date AS DATE)) * 86400)',
            $sql,
            'A DATE minus a DATE is a number of days.'
        );
        self::assertStringNotContainsString('TIMESTAMPDIFF', $sql);

        [$days] = SqlServerSqlRewriter::rewriteForOracleWithSwaps('SELECT TIMESTAMPDIFF(DAY, a, b) FROM t');
        self::assertStringContainsString('TIMESTAMPDIFF(DAY, a, b)', $days, 'Only the unit of seconds is translated.');
    }
    public function testAnAverageKeepsItsDecimals(): void
    {
        $this->assertSame('SELECT AVG( 1.0 * (progress)) FROM t', SqlServerSqlRewriter::rewrite('SELECT AVG(progress) FROM t'));
        $this->assertSame(
            'SELECT ROUND(AVG(DISTINCT 1.0 * ( COALESCE(a, 0))), 2) FROM t',
            SqlServerSqlRewriter::rewrite('SELECT ROUND(AVG(DISTINCT COALESCE(a, 0)), 2) FROM t')
        );
        $this->assertSame('SELECT \'avg(x)\' FROM t', SqlServerSqlRewriter::rewrite('SELECT \'avg(x)\' FROM t'));
    }

    public function testLengthHasAnotherName(): void
    {
        $this->assertSame('SELECT LEN(a), CHAR_LENGTH FROM t', SqlServerSqlRewriter::rewrite('SELECT LENGTH(a), CHAR_LENGTH FROM t'));
    }

    public function testAnUpdateThroughAnAliasNamesItsTableInAFromClause(): void
    {
        $this->assertSame(
            'UPDATE t SET t.count = (SELECT COUNT(*) FROM r WHERE r.tag_id = t.id)  FROM tag t WHERE t.count <> ?',
            SqlServerSqlRewriter::rewrite('UPDATE tag t SET t.count = (SELECT COUNT(*) FROM r WHERE r.tag_id = t.id) WHERE t.count <> ?')
        );
        $this->assertSame('UPDATE u SET u.active = ? FROM [user] u ', SqlServerSqlRewriter::rewrite('UPDATE user AS u SET u.active = ?'));
        $this->assertSame('UPDATE tag SET count = 0', SqlServerSqlRewriter::rewrite('UPDATE tag SET count = 0'));
    }
}
