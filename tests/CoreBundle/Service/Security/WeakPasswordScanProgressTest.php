<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Security;

use Chamilo\CoreBundle\Service\Security\WeakPasswordScanProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WeakPasswordScanProgressTest extends TestCase
{
    #[DataProvider('filters')]
    public function testFilter(string $input, ?array $expected): void
    {
        self::assertSame($expected, WeakPasswordScanProgress::parseFilter($input));
    }

    public static function filters(): iterable
    {
        yield ['', []];

        yield ['  ', []];

        yield ['1, 2; 3 001', [1, 2, 3]];

        yield ['0', null];

        yield ['abc', null];

        yield ['1,-2', null];

        yield ['1.5', null];

        yield ['99999999999999999999999999999', null];

        yield [implode(',', range(1, 5001)), null];
    }

    #[DataProvider('progressCases')]
    public function testProgress(array $input, array $expected): void
    {
        self::assertSame($expected, WeakPasswordScanProgress::advance(...$input));
    }

    public static function progressCases(): iterable
    {
        yield [[3, 0, 0, 10, false, [2]], ['cursor' => 2, 'count' => 1, 'total' => 3, 'finished' => false]];

        yield [[3, 1, 2, 10, false, [10]], ['cursor' => 10, 'count' => 2, 'total' => 2, 'finished' => true]];

        yield [[5, 2, 7, 12, false, []], ['cursor' => 7, 'count' => 2, 'total' => 2, 'finished' => true]];

        yield [[0, 0, 0, 0, false, []], ['cursor' => 0, 'count' => 0, 'total' => 0, 'finished' => true]];

        yield [[2, 2, 10, 10, true, []], ['cursor' => 10, 'count' => 2, 'total' => 2, 'finished' => true]];

        yield [[1, 1, 5, 10, false, [8]], ['cursor' => 8, 'count' => 2, 'total' => 2, 'finished' => false]];
    }
}
