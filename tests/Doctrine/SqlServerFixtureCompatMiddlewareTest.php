<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\Doctrine;

use PHPUnit\Framework\TestCase;

final class SqlServerFixtureCompatMiddlewareTest extends TestCase
{
    public function testForeignKeyChecksAreSwitchedForEveryTable(): void
    {
        $this->assertSame(
            "EXEC sp_MSforeachtable 'ALTER TABLE ? NOCHECK CONSTRAINT ALL'",
            SqlServerFixtureCompatMiddleware::translate('SET FOREIGN_KEY_CHECKS = 0')
        );
        $this->assertSame(
            "EXEC sp_MSforeachtable 'ALTER TABLE ? CHECK CONSTRAINT ALL'",
            SqlServerFixtureCompatMiddleware::translate('SET FOREIGN_KEY_CHECKS=1;')
        );
    }

    public function testTheBinaryUuidOfAFixtureBecomesANewId(): void
    {
        $this->assertSame(
            'INSERT INTO t (uuid, x) VALUES (NEWID(), 1)',
            SqlServerFixtureCompatMiddleware::translate("INSERT INTO t (uuid, x) VALUES (UNHEX(REPLACE(UUID(), '-', '')), 1)")
        );
    }

    public function testAnInsertThatGivesTheIdSwitchesTheIdentityOnAroundItself(): void
    {
        $sql = SqlServerFixtureCompatMiddleware::translate('INSERT INTO plugin_x (id, name) VALUES (1, ?);');
        $this->assertStringStartsWith("IF OBJECTPROPERTY(OBJECT_ID(N'plugin_x'), 'TableHasIdentity') = 1 SET IDENTITY_INSERT plugin_x ON; ", $sql);
        $this->assertStringContainsString('BEGIN TRY INSERT INTO plugin_x (id, name) VALUES (1, ?); END TRY', $sql);
        $this->assertStringEndsWith('SET IDENTITY_INSERT plugin_x OFF;', $sql);
    }

    public function testAnInsertThatLeavesTheIdToTheDatabaseIsLeftAlone(): void
    {
        $this->assertSame('INSERT INTO t (parent_id, x) VALUES (1, 2)', SqlServerFixtureCompatMiddleware::translate('INSERT INTO t (parent_id, x) VALUES (1, 2)'));
    }

    public function testLocksAreNotNeededByASingleProcess(): void
    {
        $this->assertSame('SELECT 1', SqlServerFixtureCompatMiddleware::translate("SELECT GET_LOCK('x', 5)"));
        $this->assertSame('SELECT 1', SqlServerFixtureCompatMiddleware::translate("SELECT RELEASE_LOCK('x')"));
    }

    public function testDatabaseIsTheSchemaForInformationSchemaAndTheDatabaseNameElsewhere(): void
    {
        $this->assertSame(
            'WHERE table_schema = SCHEMA_NAME() AND table_name = ?',
            SqlServerFixtureCompatMiddleware::translate('WHERE table_schema = DATABASE() AND table_name = ?')
        );
        $this->assertSame('SELECT DB_NAME()', SqlServerFixtureCompatMiddleware::translate('SELECT DATABASE()'));
    }

    public function testNowAndIntervalsAreWrittenTheSqlServerWay(): void
    {
        $this->assertSame('INSERT INTO t (d) VALUES (GETDATE())', SqlServerFixtureCompatMiddleware::translate('INSERT INTO t (d) VALUES (NOW())'));
        $this->assertSame('SELECT DATEADD(day, -3, GETDATE())', SqlServerFixtureCompatMiddleware::translate('SELECT DATE_SUB(NOW(), INTERVAL 3 DAY)'));
        $this->assertSame('SELECT DATEADD(month, 2, d)', SqlServerFixtureCompatMiddleware::translate('SELECT DATE_ADD(d, INTERVAL 2 MONTH)'));
    }

    public function testTheColumnNamedPublicIsQuotedButNotInsideAStringLiteral(): void
    {
        $this->assertSame(
            "INSERT INTO resource_node (title, [public], uuid) VALUES ('a public node', 0, NEWID())",
            SqlServerFixtureCompatMiddleware::translate("INSERT INTO resource_node (title, public, uuid) VALUES ('a public node', 0, UNHEX(REPLACE(UUID(), '-', '')))")
        );
        $this->assertSame('SELECT rn.[public] FROM resource_node rn WHERE [public] = 1', SqlServerFixtureCompatMiddleware::translate('SELECT rn.public FROM resource_node rn WHERE public = 1'));
        $this->assertSame('SELECT [public] FROM t', SqlServerFixtureCompatMiddleware::translate('SELECT [public] FROM t'));
    }

    public function testTheUserColumnOfTheSurveyAnswersIsQuotedBecauseABareUserIsAFunction(): void
    {
        $this->assertSame(
            'SELECT DISTINCT [user] FROM c_survey_answer WHERE survey_id = ?',
            SqlServerFixtureCompatMiddleware::translate('SELECT DISTINCT user FROM c_survey_answer WHERE survey_id = ?')
        );
        $this->assertSame('SELECT user FROM c_other', SqlServerFixtureCompatMiddleware::translate('SELECT user FROM c_other'), 'Other tables are the business of the production rewriter');
    }

    public function testAStatementWithoutMySqlOnlyConstructsIsLeftAlone(): void
    {
        $sql = 'SELECT id FROM user WHERE username = ? ORDER BY id';

        $this->assertSame($sql, SqlServerFixtureCompatMiddleware::translate($sql));
    }
}
