<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\Oracle12cPlatform;
use Chamilo\CoreBundle\Doctrine\Dbal\OracleMiddleware;
use Doctrine\DBAL\Driver\OCI8\Driver as Oci8Driver;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySqlDriver;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\VersionAwarePlatformDriver;
use PHPUnit\Framework\TestCase;

/**
 * DBAL cuts every Oracle identifier to 30 characters (the limit of Oracle 12.1). Chamilo supports Oracle 12.2 and
 * newer, which accept 128 bytes: the middleware gives DBAL a platform that says so, whichever way DBAL asks for it
 * (it asks for the platform of the server version once connected), and leaves MySQL alone.
 */
final class OracleMiddlewarePlatformTest extends TestCase
{
    public function testOraclePlatformAcceptsOracle12cIdentifiers(): void
    {
        self::assertSame(30, (new OraclePlatform())->getMaxIdentifierLength(), 'This is what DBAL does by itself.');
        self::assertSame(128, (new Oracle12cPlatform())->getMaxIdentifierLength());
    }

    public function testBothWaysOfAskingForThePlatformGiveTheLongIdentifierOne(): void
    {
        $driver = (new OracleMiddleware())->wrap(new Oci8Driver());
        self::assertInstanceOf(VersionAwarePlatformDriver::class, $driver);

        self::assertInstanceOf(Oracle12cPlatform::class, $driver->getDatabasePlatform());
        self::assertInstanceOf(Oracle12cPlatform::class, $driver->createDatabasePlatformForVersion('23.6.0.0.0'));
    }

    public function testTheTriggerThatFollowsAnIdInsertedByHandStopsAfterAThousandSteps(): void
    {
        $trigger = implode("\n", (new Oracle12cPlatform())->getCreateAutoincrementSql('id', 'a_table', 1));
        $dbal = implode("\n", (new OraclePlatform())->getCreateAutoincrementSql('id', 'a_table', 1));

        // DBAL's own trigger loops until the sequence reaches the id: a row with an id of a billion ran for hours.
        self::assertStringContainsString('WHILE (last_InsertID > last_Sequence) LOOP', $dbal);
        self::assertStringContainsString('WHILE (last_InsertID > last_Sequence AND last_Steps < 1000) LOOP', $trigger);
        self::assertStringContainsString('last_Steps := last_Steps + 1;', $trigger);
        self::assertStringContainsString('A_TABLE_SEQ.NEXTVAL INTO :NEW.ID', $trigger, 'The id that is not given still comes from the sequence.');
    }

    public function testAFragmentThatIsNotASelectGetsTheRowLimitingClauseInsteadOfLosingTheLimit(): void
    {
        $platform = new Oracle12cPlatform();

        // Database::addLimit('', 2, 1): the fragment that the legacy code appends to its own statement.
        self::assertSame(' OFFSET 1 ROWS FETCH NEXT 2 ROWS ONLY', $platform->modifyLimitQuery('', 2, 1));
        self::assertSame(' OFFSET 0 ROWS FETCH NEXT 2 ROWS ONLY', $platform->modifyLimitQuery('', 2));
        self::assertSame('', $platform->modifyLimitQuery('', null, 0));
        // DBAL still wraps a whole SELECT, which the ORM builds.
        self::assertStringStartsWith('SELECT a.* FROM (SELECT id FROM t) a WHERE ROWNUM <= 2', $platform->modifyLimitQuery('SELECT id FROM t', 2));
    }

    public function testMySqlKeepsItsOwnPlatform(): void
    {
        $driver = (new OracleMiddleware())->wrap(new MySqlDriver());

        self::assertInstanceOf(MySQLPlatform::class, $driver->getDatabasePlatform());
    }
}
