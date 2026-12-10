<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\PostgreSqlReservedTableMiddleware;
use Chamilo\CoreBundle\Doctrine\Dbal\ReservedTableSqlRewriter;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PgSqlDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * "user" is a reserved word in PostgreSQL: the raw SQL of the legacy code, written for MySQL where it is a
 * plain table name, must reach PostgreSQL with it quoted, and must reach every other platform untouched.
 */
final class ReservedTableSqlRewriterTest extends TestCase
{
    #[DataProvider('rewrittenProvider')]
    public function testQuotesTheTableWherePostgreSqlNeedsIt(string $sql, string $expected): void
    {
        self::assertSame($expected, ReservedTableSqlRewriter::rewrite($sql));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rewrittenProvider(): iterable
    {
        yield 'from with alias' => ['SELECT * FROM user u WHERE u.id = 1', 'SELECT * FROM "user" u WHERE u.id = 1'];

        yield 'join' => ['SELECT 1 FROM c INNER JOIN user u ON u.id = c.user_id', 'SELECT 1 FROM c INNER JOIN "user" u ON u.id = c.user_id'];

        yield 'insert' => ['INSERT INTO user (id) VALUES (1)', 'INSERT INTO "user" (id) VALUES (1)'];

        yield 'update' => ['UPDATE user SET active = 1', 'UPDATE "user" SET active = 1'];

        yield 'delete' => ['DELETE FROM user WHERE id = 1', 'DELETE FROM "user" WHERE id = 1'];

        yield 'qualifier' => ['SELECT user.id FROM user', 'SELECT "user".id FROM "user"'];

        yield 'from list' => ['SELECT 1 FROM a, user b, c', 'SELECT 1 FROM a, "user" b, c'];

        yield 'lower case multi line' => ["select *\nfrom\n  user\nwhere 1", "select *\nfrom\n  \"user\"\nwhere 1"];

        yield 'truncate' => ['TRUNCATE user', 'TRUNCATE "user"'];

        yield 'from list after a derived table' => ['SELECT 1 FROM (SELECT 2) s, user u', 'SELECT 1 FROM (SELECT 2) s, "user" u'];

        yield 'alias named like the table' => ['SELECT user.id FROM user user INNER JOIN c ON user.id = c.u', 'SELECT "user".id FROM "user" "user" INNER JOIN c ON "user".id = c.u'];

        yield 'subquery' => ['SELECT (SELECT COUNT(*) FROM user) AS n', 'SELECT (SELECT COUNT(*) FROM "user") AS n'];
    }

    /**
     * PostgreSQL folds an unquoted alias to lower case; the legacy code reads rows by the exact key it wrote.
     */
    #[DataProvider('camelCaseProvider')]
    public function testQuotesTheCamelCaseAliasesWherePostgreSqlFoldsThem(string $sql, string $expected): void
    {
        self::assertSame($expected, ReservedTableSqlRewriter::rewrite($sql));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function camelCaseProvider(): iterable
    {
        yield 'alias and its use' => [
            'SELECT SUM(vote) AS totalScore FROM t ORDER BY totalScore DESC',
            'SELECT SUM(vote) AS "totalScore" FROM t ORDER BY "totalScore" DESC',
        ];

        yield 'qualified alias of a derived table' => ['SELECT d.userId FROM (SELECT 1 AS userId) d', 'SELECT d."userId" FROM (SELECT 1 AS "userId") d'];

        yield 'with the user table' => ['SELECT u.id AS userId FROM user u', 'SELECT u.id AS "userId" FROM "user" u'];

        yield 'a function call is not an alias' => ['SELECT myFunc(1), COALESCE(a, 0) AS total_score FROM t', 'SELECT myFunc(1), COALESCE(a, 0) AS total_score FROM t'];

        yield 'a named parameter is left alone' => ['SELECT 1 AS aliasName FROM t WHERE a = :userId AND b = ?', 'SELECT 1 AS "aliasName" FROM t WHERE a = :userId AND b = ?'];

        yield 'a literal and a comment are left alone' => ["SELECT 'totalScore' /* userId */ -- courseId\n FROM t", "SELECT 'totalScore' /* userId */ -- courseId\n FROM t"];

        yield 'upper case words are keywords, not aliases' => ['SELECT COUNT(*) AS N FROM t GROUP BY Id', 'SELECT COUNT(*) AS N FROM t GROUP BY Id'];

        yield 'already quoted' => ['SELECT 1 AS "userId"', 'SELECT 1 AS "userId"'];
    }

    #[DataProvider('likeProvider')]
    public function testLikeBecomesIlikeBecausePostgreSqlIsCaseSensitive(string $sql, string $expected): void
    {
        self::assertSame($expected, ReservedTableSqlRewriter::rewrite($sql));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function likeProvider(): iterable
    {
        yield 'positional' => ['SELECT 1 FROM t WHERE a LIKE ?', 'SELECT 1 FROM t WHERE a ILIKE ?'];

        yield 'not like named' => ['SELECT 1 FROM t WHERE a NOT LIKE :p', 'SELECT 1 FROM t WHERE a NOT ILIKE :p'];

        yield 'lower case' => ['select 1 from t where x like y', 'select 1 from t where x ilike y'];

        yield 'escape clause' => ["SELECT 1 FROM t WHERE a LIKE '%\\_%' ESCAPE '\\'", "SELECT 1 FROM t WHERE a ILIKE '%\\_%' ESCAPE '\\'"];

        yield 'several, with the user table' => [
            "SELECT 1 FROM user u WHERE u.username LIKE ? OR u.email LIKE '%a%'",
            "SELECT 1 FROM \"user\" u WHERE u.username ILIKE ? OR u.email ILIKE '%a%'",
        ];

        yield 'multi line' => ["WHERE a\nLIKE ?", "WHERE a\nILIKE ?"];

        yield 'doctrine generated' => ['SELECT u0_.id FROM t u0_ WHERE u0_.title LIKE ? AND u0_.x NOT LIKE ?', 'SELECT u0_.id FROM t u0_ WHERE u0_.title ILIKE ? AND u0_.x NOT ILIKE ?'];

        yield 'create table like is not the operator' => ['CREATE TABLE a (LIKE b INCLUDING ALL)', 'CREATE TABLE a (LIKE b INCLUDING ALL)'];
    }

    #[DataProvider('untouchedProvider')]
    public function testLeavesLiteralsCommentsColumnsAndOtherNamesAlone(string $sql): void
    {
        self::assertSame($sql, ReservedTableSqlRewriter::rewrite($sql));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untouchedProvider(): iterable
    {
        yield 'literal' => ["INSERT INTO log (m) VALUES ('FROM user x')"];

        yield 'quoted already' => ['SELECT * FROM "user" u'];

        yield 'backtick' => ['SELECT * FROM `user` u'];

        yield 'column in select list' => ['SELECT a, user FROM t'];

        yield 'column of a table' => ['SELECT t.user FROM t'];

        yield 'longer names' => ['SELECT user_id FROM user_rel_user ur JOIN userfield f ON 1 = 1'];

        yield 'comment' => ["SELECT 1 -- from user\nFROM t"];

        yield 'block comment' => ['SELECT 1 /* FROM user */ FROM t'];

        yield 'no user at all' => ['SELECT 1'];

        yield 'like in a literal' => ["SELECT 'a LIKE b' FROM t"];

        yield 'like in comments' => ["SELECT 1 /* LIKE x */ -- a LIKE b\nFROM t"];

        yield 'already ilike' => ['SELECT 1 FROM t WHERE a ILIKE ? AND b NOT ILIKE ?'];

        yield 'identifier containing like' => ['SELECT like_count, unlike, liked FROM t WHERE like_count > 1'];

        yield 'quoted identifier' => ['SELECT "like" FROM t'];

        yield 'qualified column' => ['SELECT t.like FROM t'];
    }

    public function testOnlyThePostgreSqlDriverIsWrapped(): void
    {
        $middleware = new PostgreSqlReservedTableMiddleware();
        $mysql = new MySqlDriver();

        self::assertSame($mysql, $middleware->wrap($mysql), 'MySQL/MariaDB keeps its driver, so its SQL never changes.');
        self::assertNotSame($pg = new PgSqlDriver(), $middleware->wrap($pg));
    }

    public function testPostgreSqlPlatformWritesBooleanLiteralsAsNumbers(): void
    {
        $driver = (new PostgreSqlReservedTableMiddleware())->wrap(new PgSqlDriver());

        self::assertSame(1, $driver->createDatabasePlatformForVersion('16')->convertBooleans(true));
        self::assertSame(0, $driver->getDatabasePlatform()->convertBooleans(false));
    }
}
