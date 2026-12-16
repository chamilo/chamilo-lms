<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Type;

use Chamilo\CoreBundle\Doctrine\Type\OracleUuidType;
use Doctrine\DBAL\Platforms\OraclePlatform;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Oracle read the 16 binary bytes of Symfony's type as hexadecimal text (ORA-01465): the UUID travels as its 36
 * characters instead.
 */
final class OracleUuidTypeTest extends TestCase
{
    public function testTheUuidIsStoredAsItsRfc4122Text(): void
    {
        $type = new OracleUuidType();
        $platform = new OraclePlatform();
        $uuid = Uuid::v7();

        self::assertSame('CHAR(36)', $type->getSQLDeclaration([], $platform));
        self::assertSame($uuid->toRfc4122(), $type->convertToDatabaseValue($uuid, $platform));
        self::assertTrue($uuid->equals($type->convertToPHPValue($uuid->toRfc4122(), $platform)));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
    }
}
