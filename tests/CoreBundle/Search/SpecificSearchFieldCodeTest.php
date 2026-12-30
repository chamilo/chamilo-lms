<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Search;

use Chamilo\CoreBundle\Search\SpecificSearchFieldCode;
use PHPUnit\Framework\TestCase;

final class SpecificSearchFieldCodeTest extends TestCase
{
    public function testAllocationPreservesLegacyPrefixes(): void
    {
        self::assertSame('M', SpecificSearchFieldCode::allocate(' math ', []));
        self::assertSame('A', SpecificSearchFieldCode::allocate('Science', ['s']));
        self::assertSame('A', SpecificSearchFieldCode::allocate('Chemistry', []));
        self::assertSame('B', SpecificSearchFieldCode::allocate('2026', ['a']));
        self::assertNull(SpecificSearchFieldCode::allocate('Keywords', str_split('ABDEFGHIJKLMNPQRSTUVWXY')));
    }
}
