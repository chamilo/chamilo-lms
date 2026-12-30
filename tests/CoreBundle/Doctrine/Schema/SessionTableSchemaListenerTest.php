<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Schema\SessionTableSchemaListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * The installation of a server that has oci8 but not pdo_oci must not stop at the session table.
 */
final class SessionTableSchemaListenerTest extends TestCase
{
    public function testOracleGetsTheSessionTableWithoutAnyPdoConnection(): void
    {
        // A handler whose DSN can never be opened: any attempt to connect would throw.
        $handler = new PdoSessionHandler('oci:dbname=//unreachable.invalid:1/none');
        $schema = new Schema();

        (new SessionTableSchemaListener($handler))->postGenerateSchema($this->eventOf(new OraclePlatform(), $schema));

        $this->assertTrue($schema->hasTable('php_session'));
        $table = $schema->getTable('php_session');
        $this->assertSame(['sess_id', 'sess_data', 'sess_lifetime', 'sess_time'], array_keys($table->getColumns()));
        $this->assertSame(Types::STRING, Type::lookupName($table->getColumn('sess_id')->getType()));
        $this->assertSame(128, $table->getColumn('sess_id')->getLength());
        $this->assertSame(Types::BLOB, Type::lookupName($table->getColumn('sess_data')->getType()));
        foreach (['sess_id', 'sess_data', 'sess_lifetime', 'sess_time'] as $column) {
            $this->assertTrue($table->getColumn($column)->getNotnull(), $column);
        }
        $this->assertSame(['sess_id'], $table->getPrimaryKey()?->getColumns());
        $this->assertTrue($table->hasIndex('sess_lifetime_idx'));
    }

    public function testAnExistingSessionTableIsLeftAlone(): void
    {
        $schema = new Schema();
        $schema->createTable('php_session')->addColumn('mine', Types::INTEGER);

        (new SessionTableSchemaListener(new PdoSessionHandler('oci:dbname=//unreachable.invalid:1/none')))
            ->postGenerateSchema($this->eventOf(new OraclePlatform(), $schema))
        ;

        $this->assertSame(['mine'], array_keys($schema->getTable('php_session')->getColumns()));
    }

    private function eventOf(OraclePlatform $platform, Schema $schema): GenerateSchemaEventArgs
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new GenerateSchemaEventArgs($entityManager, $schema);
    }
}
