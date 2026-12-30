<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Type;

use Chamilo\CoreBundle\Doctrine\Type\OracleStringType;
use Chamilo\CoreBundle\Doctrine\Type\OracleTextType;
use Doctrine\DBAL\Platforms\OraclePlatform;
use PHPUnit\Framework\TestCase;

/**
 * Oracle stores an empty string as NULL, and the entities declare plain strings: what comes back NULL is the empty
 * string the code wrote.
 */
final class OracleTextTypesTest extends TestCase
{
    public function testNullComesBackAsTheEmptyString(): void
    {
        $platform = new OraclePlatform();

        foreach ([new OracleStringType(), new OracleTextType()] as $type) {
            self::assertSame('', $type->convertToPHPValue(null, $platform), $type::class);
            self::assertSame('a title', $type->convertToPHPValue('a title', $platform), $type::class);
            self::assertSame('', $type->convertToPHPValue('', $platform), $type::class);
        }
    }
}
