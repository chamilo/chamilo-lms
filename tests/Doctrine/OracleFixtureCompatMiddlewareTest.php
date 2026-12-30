<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\Doctrine;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OracleFixtureCompatMiddlewareTest extends TestCase
{
    #[DataProvider('statements')]
    public function testTranslatesTheMySqlOnlySqlOfTheFixtures(string $mysql, string $oracle): void
    {
        self::assertSame($oracle, OracleFixtureCompatMiddleware::translate($mysql));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function statements(): iterable
    {
        yield 'uuid' => [
            "INSERT INTO user (username, uuid) VALUES (?, UNHEX(REPLACE(UUID(), '-', '')))",
            'INSERT INTO user (username, uuid) VALUES (?, LOWER(REGEXP_REPLACE(RAWTOHEX(SYS_GUID()), \'([0-9A-F]{8})([0-9A-F]{4})[0-9A-F]([0-9A-F]{3})[0-9A-F]([0-9A-F]{3})([0-9A-F]{12})\', \'\1-\2-4\3-a\4-\5\')))',
        ];

        yield 'reserved columns of an insert' => [
            "INSERT INTO resource_node (title, level, path, public) VALUES ('level', 0, ?, 0)",
            "INSERT INTO resource_node (title, \"LEVEL\", path, \"PUBLIC\") VALUES ('level', 0, ?, 0)",
        ];

        yield 'a reserved column that is already quoted is left as it is' => [
            'INSERT INTO resource_node (title, "LEVEL") VALUES (?, 0)',
            'INSERT INTO resource_node (title, "LEVEL") VALUES (?, 0)',
        ];

        yield 'the cross-suite named lock needs nothing in a single process' => [
            "SELECT GET_LOCK('chamilo_test_resource_nodes', 300)",
            'SELECT 1 FROM DUAL',
        ];

        yield 'foreign key checks are deferred, which keeps the test transaction' => [
            'SET FOREIGN_KEY_CHECKS = 0',
            'SET CONSTRAINTS ALL DEFERRED',
        ];

        yield 'an alias that is a type name' => [
            'SELECT COUNT(*) AS number FROM course c',
            'SELECT COUNT(*) AS "NUMBER" FROM course c',
        ];

        yield 'a cast to number is a type, not an alias' => [
            'SELECT CAST(a AS number) FROM t',
            'SELECT CAST(a AS number) FROM t',
        ];

        yield 'a date minus an interval' => [
            "SELECT DATE('2026-03-31' - INTERVAL 1 MONTH)",
            "SELECT ADD_MONTHS(TO_DATE('2026-03-31', 'YYYY-MM-DD'), -1)",
        ];

        yield 'a reserved column of an insert' => [
            'INSERT INTO message_attachment (message_id, path, size, filename) VALUES (?, ?, 1, ?)',
            'INSERT INTO message_attachment (message_id, path, "SIZE", filename) VALUES (?, ?, 1, ?)',
        ];

        yield 'nothing to translate' => ['SELECT id FROM c_quiz WHERE iid = 3', 'SELECT id FROM c_quiz WHERE iid = 3'];
    }
}
