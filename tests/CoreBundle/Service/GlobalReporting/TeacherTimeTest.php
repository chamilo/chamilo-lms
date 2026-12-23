<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Service\GlobalReporting\TeacherTimeQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class TeacherTimeTest extends TestCase
{
    public function testInclusiveEndDate(): void
    {
        self::assertSame(
            ['start' => '2024-02-01', 'end' => '2024-03-01'],
            TeacherTimeQuery::bounds('2024-02-01', '2024-02-29', '2024-02-29')
        );
        self::assertSame('2026-01-01', TeacherTimeQuery::bounds('2025-12-31', '2025-12-31', '2026-01-01')['end']);
    }

    #[DataProvider('invalidRanges')]
    public function testInvalidDates(string $from, string $until): void
    {
        $this->expectException(BadRequestHttpException::class);
        TeacherTimeQuery::bounds($from, $until, '2024-12-31');
    }

    public static function invalidRanges(): iterable
    {
        yield ['2024-02-30', '2024-03-01'];

        yield ['2024-02-01', '2024-01-31'];

        yield ['2024-02-01', '2025-01-01'];

        yield ['yesterday', '2024-03-01'];
    }

    public function testLongDurationsDoNotWrapAtMidnight(): void
    {
        self::assertSame('100:01:01', TeacherTimeQuery::duration(360061));
        self::assertSame('00:00:00', TeacherTimeQuery::duration(0));
        self::assertSame('25h01\'01"', TeacherTimeQuery::duration(90061, 'h'));
    }

    public function testReportAudiences(): void
    {
        self::assertTrue(TeacherTimeQuery::allowed(false, true, false, false));
        self::assertTrue(TeacherTimeQuery::allowed(true, true, false, false));
        self::assertFalse(TeacherTimeQuery::allowed(false, false, true, true));
        self::assertTrue(TeacherTimeQuery::allowed(true, false, true, false));
        self::assertTrue(TeacherTimeQuery::allowed(true, false, false, true));
        self::assertFalse(TeacherTimeQuery::allowed(true, false, false, false));
    }
}
