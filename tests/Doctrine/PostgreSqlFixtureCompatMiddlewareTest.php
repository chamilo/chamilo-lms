<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\Doctrine;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class PostgreSqlFixtureCompatMiddlewareTest extends TestCase
{
    public function testForeignKeyChecksBecomeTheReplicationRole(): void
    {
        $this->assertSame('SET session_replication_role = replica', PostgreSqlFixtureCompatMiddleware::translate('SET FOREIGN_KEY_CHECKS = 0'));
        $this->assertSame('SET session_replication_role = DEFAULT', PostgreSqlFixtureCompatMiddleware::translate('set foreign_key_checks=1;'));
    }

    public function testBinaryUuidLocksAndBackticks(): void
    {
        $this->assertSame(
            'INSERT INTO t (uuid, "qualify") VALUES (gen_random_uuid(), 1)',
            PostgreSqlFixtureCompatMiddleware::translate("INSERT INTO t (uuid, `qualify`) VALUES (UNHEX(REPLACE(UUID(), '-', '')), 1)")
        );
        $this->assertSame('SELECT 1', PostgreSqlFixtureCompatMiddleware::translate("SELECT GET_LOCK('chamilo_test', 300)"));
        $this->assertSame('SELECT 1', PostgreSqlFixtureCompatMiddleware::translate("SELECT RELEASE_LOCK('chamilo_test')"));
        $this->assertSame('WHERE table_schema = current_schema()', PostgreSqlFixtureCompatMiddleware::translate('WHERE table_schema = DATABASE()'));
    }

    public function testTheBareUserColumnOfTheSurveyAnswersIsQuoted(): void
    {
        $this->assertSame(
            'INSERT INTO c_survey_answer (survey_id, value, "user", c_lp_item_id) VALUES (?, 1, ?, 0)',
            PostgreSqlFixtureCompatMiddleware::translate('INSERT INTO c_survey_answer (survey_id, value, user, c_lp_item_id) VALUES (?, 1, ?, 0)')
        );
        $this->assertSame('INSERT INTO c_other (user_id) VALUES (1)', PostgreSqlFixtureCompatMiddleware::translate('INSERT INTO c_other (user_id) VALUES (1)'));
        $this->assertSame('SELECT "user" FROM c_survey_answer WHERE survey_id = ?', PostgreSqlFixtureCompatMiddleware::translate('SELECT user FROM c_survey_answer WHERE survey_id = ?'));
        $this->assertSame("SELECT 'user' FROM c_survey_answer a WHERE a.user = 'it''s user'", PostgreSqlFixtureCompatMiddleware::translate("SELECT 'user' FROM c_survey_answer a WHERE a.user = 'it''s user'"));
    }

    public function testBinaryUuidParametersBecomeTheirTextForm(): void
    {
        $uuid = Uuid::v4();
        $this->assertSame($uuid->toRfc4122(), PostgreSqlFixtureCompatMiddleware::uuidText($uuid->toBinary()));
        $this->assertSame('plain text 16chr', PostgreSqlFixtureCompatMiddleware::uuidText('plain text 16chr'));
        $this->assertSame(7, PostgreSqlFixtureCompatMiddleware::uuidText(7));
        $this->assertSame('short', PostgreSqlFixtureCompatMiddleware::uuidText('short'));
    }

    public function testOrdinarySqlIsLeftAlone(): void
    {
        $sql = 'SELECT id FROM course WHERE code = ? AND title <> \'a\'';
        $this->assertSame($sql, PostgreSqlFixtureCompatMiddleware::translate($sql));
    }
}
