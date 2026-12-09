<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Doctrine\Type;

use Chamilo\CoreBundle\Doctrine\Schema\PortableSchemaListener;
use Chamilo\CoreBundle\Doctrine\Type\PostgreSqlBooleanType;
use Chamilo\CoreBundle\Doctrine\Type\TolerantJsonType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

/**
 * The code compares booleans with 1/0 and LIKEs/DISTINCTs the json columns: PostgreSQL needs SMALLINT and TEXT for
 * that, while MySQL/MariaDB keeps the declarations (and so the DDL of every existing installation).
 */
final class PortableTypesTest extends TestCase
{
    public function testBooleanIsASmallInt(): void
    {
        self::assertSame('SMALLINT', (new PostgreSqlBooleanType())->getSQLDeclaration([], new PostgreSQLPlatform()));
    }

    public function testBooleanRoundTripsAs01OnPostgreSql(): void
    {
        $type = new PostgreSqlBooleanType();
        $pg = new PostgreSQLPlatform();

        self::assertSame(1, $type->convertToDatabaseValue(true, $pg));
        self::assertSame(0, $type->convertToDatabaseValue(false, $pg));
        self::assertNull($type->convertToDatabaseValue(null, $pg));
        self::assertTrue($type->convertToPHPValue(1, $pg));
        self::assertFalse($type->convertToPHPValue('0', $pg));
        self::assertSame(ParameterType::INTEGER, $type->getBindingType());
    }

    public function testJsonIsTextOnPostgreSqlOnly(): void
    {
        $type = new TolerantJsonType();

        self::assertSame('TEXT', $type->getSQLDeclaration([], new PostgreSQLPlatform()));
        self::assertNotSame('TEXT', $type->getSQLDeclaration([], new MySQLPlatform()));
    }

    public function testBooleanColumnDefaultsBecomeNumbersOnPostgreSqlOnly(): void
    {
        $build = static function (): Schema {
            $schema = new Schema();
            $table = $schema->createTable('t');
            $table->addColumn('on', 'integer')->setType(new PostgreSqlBooleanType())->setDefault(true);
            $table->addColumn('off', 'integer')->setType(new PostgreSqlBooleanType())->setDefault(false);

            return $schema;
        };

        $schema = $build();
        PortableSchemaListener::adapt($schema, new PostgreSQLPlatform());
        self::assertSame(1, $schema->getTable('t')->getColumn('on')->getDefault());
        self::assertSame(0, $schema->getTable('t')->getColumn('off')->getDefault());

        $schema = $build();
        PortableSchemaListener::adapt($schema, new MySQLPlatform());
        self::assertTrue($schema->getTable('t')->getColumn('on')->getDefault());
    }
}
