<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Service\StudentSuccess\LearnerQuotaWindow;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

use const DATE_ATOM;

final class LearnerQuotaWindowTest extends TestCase
{
    public function testWeekStartsOnMondayInPlatformTimezone(): void
    {
        $now = new DateTimeImmutable('2026-12-07T02:00:00Z');
        $bounds = LearnerQuotaWindow::bounds($now, new DateTimeZone('America/Lima'), 'week');
        self::assertSame('2026-11-30T00:00:00-05:00', $bounds['start']->format(DATE_ATOM));
        self::assertSame('2026-12-07T00:00:00-05:00', $bounds['end']->format(DATE_ATOM));
    }

    public function testCalendarDayAcrossDaylightSavingTime(): void
    {
        $bounds = LearnerQuotaWindow::bounds(new DateTimeImmutable('2026-03-29T12:00:00Z'), new DateTimeZone('Europe/Paris'), 'day');
        self::assertSame(23 * 3600, $bounds['end']->getTimestamp() - $bounds['start']->getTimestamp());
    }

    public function testQuotaIncludesCallerSuppliedCompletedAndDeletedCount(): void
    {
        $now = new DateTimeImmutable('2026-12-04T12:00:00Z');
        $zone = new DateTimeZone('America/Lima');
        $result = LearnerQuotaWindow::evaluate($now, $zone, 'week', 3, 3, 60, $now->modify('-2 hours'), false, 0, 0);
        self::assertSame(0, $result['remaining']);
        self::assertSame('quota_exceeded', $result['blockedReason']);
        self::assertSame('2026-12-07T00:00:00-05:00', $result['nextAllowedAt']->format(DATE_ATOM));
    }

    public function testPendingThenCooldownThenBudget(): void
    {
        $now = new DateTimeImmutable('2026-12-04T12:00:00Z');
        $zone = new DateTimeZone('UTC');
        $last = $now->modify('-30 minutes');
        self::assertSame('request_in_progress', LearnerQuotaWindow::evaluate($now, $zone, 'week', 3, 3, 60, $last, true, 100, 100)['blockedReason']);
        $cooldown = LearnerQuotaWindow::evaluate($now, $zone, 'week', 3, 1, 60, $last, false, 0, 0);
        self::assertSame('cooldown', $cooldown['blockedReason']);
        self::assertSame('2026-12-04T12:30:00+00:00', $cooldown['nextAllowedAt']->format(DATE_ATOM));
        $combined = LearnerQuotaWindow::evaluate($now, $zone, 'week', 3, 3, 60, $last, false, 100, 100);
        self::assertSame('cooldown', $combined['blockedReason']);
        self::assertSame('2027-01-01T00:00:00+00:00', $combined['nextAllowedAt']->format(DATE_ATOM));
        $budget = LearnerQuotaWindow::evaluate($now, $zone, 'month', 3, 1, 0, $last, false, 100, 100);
        self::assertSame('budget_exhausted', $budget['blockedReason']);
        self::assertSame('2027-01-01T00:00:00+00:00', $budget['nextAllowedAt']->format(DATE_ATOM));
    }

    public function testUnlimitedRequests(): void
    {
        $now = new DateTimeImmutable('2026-12-04T12:00:00Z');
        $result = LearnerQuotaWindow::evaluate($now, new DateTimeZone('UTC'), 'day', 0, 100, 0, $now, false, 0, 500);
        self::assertNull($result['remaining']);
        self::assertNull($result['blockedReason']);
        self::assertNull($result['nextAllowedAt']);
    }
}
