<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Announcement;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Service\Announcement\RelativeSessionAnnouncementService;
use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RelativeSessionAnnouncementTimingTest extends TestCase
{
    #[DataProvider('timingCases')]
    public function testDueDateIsRelativeToEachRegistration(string $registered, int $days, string $created, string $now, bool $expected): void
    {
        self::assertSame($expected, RelativeSessionAnnouncementService::isDue(
            new DateTimeImmutable($registered),
            $days,
            new DateTimeImmutable($created),
            new DateTimeImmutable($now),
        ));
    }

    public static function timingCases(): array
    {
        return [
            'welcome at registration' => ['2026-11-20T09:00:00Z', 0, '2026-11-20T08:00:00Z', '2026-11-20T09:00:00Z', true],
            'seven days elapsed' => ['2026-11-20T09:00:00Z', 7, '2026-11-20T08:00:00Z', '2026-11-27T09:00:00Z', true],
            'one second too early' => ['2026-11-20T09:00:00Z', 7, '2026-11-20T08:00:00Z', '2026-11-27T08:59:59Z', false],
            'second learner not yet due' => ['2026-11-21T09:00:00Z', 7, '2026-11-20T08:00:00Z', '2026-11-27T09:00:00Z', false],
            'do not replay preexisting overdue messages' => ['2026-11-19T09:00:00Z', 0, '2026-11-20T08:00:00Z', '2026-11-27T09:00:00Z', false],
            'existing learner whose reminder is still upcoming' => ['2026-11-19T09:00:00Z', 7, '2026-11-20T08:00:00Z', '2026-11-27T09:00:00Z', true],
            'negative offset rejected' => ['2026-11-20T09:00:00Z', -1, '2026-11-18T08:00:00Z', '2026-11-27T09:00:00Z', false],
            'UTC day across daylight saving' => ['2026-03-28T10:00:00+01:00', 1, '2026-03-28T08:00:00Z', '2026-03-29T09:00:00Z', true],
        ];
    }

    public function testPositiveDurationIsTheSessionModeDiscriminator(): void
    {
        $session = (new Session())->setDuration(30)->setAccessStartDate(null)->setAccessEndDate(null);
        self::assertTrue(RelativeSessionAnnouncementService::isDurationSession($session));
        $session->setAccessStartDate(new DateTime('2026-11-20T00:00:00Z'));
        self::assertTrue(RelativeSessionAnnouncementService::isDurationSession($session));
        $session->setAccessStartDate(null)->setDuration(0);
        self::assertFalse(RelativeSessionAnnouncementService::isDurationSession($session));
    }
}
