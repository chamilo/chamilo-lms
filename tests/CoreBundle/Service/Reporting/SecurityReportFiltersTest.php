<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\SecurityReportFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class SecurityReportFiltersTest extends TestCase
{
    public function testHiddenIpCannotBeUsedAsAFilter(): void
    {
        $request = new Request(['ip' => '192.0.2.1', 'username' => ' demo ', 'from' => '2026-12-17', 'to' => '2026-12-17']);
        self::assertSame(['ip' => '', 'from' => '2026-12-17', 'to' => '2026-12-17', 'username' => 'demo'], SecurityReportFilters::fromRequest($request, true, false));
        self::assertSame('192.0.2.1', SecurityReportFilters::fromRequest($request, false, false)['ip']);
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDates(string $from, string $to): void
    {
        $this->expectException(BadRequestHttpException::class);
        SecurityReportFilters::fromRequest(new Request(['from' => $from, 'to' => $to]), false, true);
    }

    public static function invalidDates(): iterable
    {
        yield ['2026-02-30', ''];

        yield ['2026-12-18', '2026-12-17'];

        yield ['', '2026-1-1'];
    }
}
