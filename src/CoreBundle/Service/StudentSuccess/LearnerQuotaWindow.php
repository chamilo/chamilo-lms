<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\StudentSuccess;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Pure calendar and cooldown calculation; database reservation/locking belongs to the caller. */
final class LearnerQuotaWindow
{
    /**
     * @return array{start: DateTimeImmutable, end: DateTimeImmutable}
     */
    public static function bounds(DateTimeImmutable $now, DateTimeZone $zone, string $period): array
    {
        $local = $now->setTimezone($zone)->setTime(0, 0);
        $start = match ($period) {
            'day' => $local,
            'week' => $local->modify('-'.((int) $local->format('N') - 1).' days'),
            'month' => $local->modify('first day of this month'),
            default => throw new InvalidArgumentException('Invalid learner quota period.'),
        };
        $start = $start->setTime(0, 0);
        $end = $start->modify(match ($period) {
            'day' => '+1 day',
            'week' => '+1 week',
            'month' => '+1 month',
        })->setTime(0, 0);

        return ['start' => $start, 'end' => $end];
    }

    /**
     * The caller must count completed AND deleted_by_user rows in the calendar window,
     * use completion timestamps, and exclude failed/rejected rows from the request count.
     * Pending state and budget must be read under the same reservation lock before calling a provider.
     *
     * @return array{limit: int, used: int, remaining: int|null, periodStart: DateTimeImmutable, periodEnd: DateTimeImmutable, blockedReason: string|null, nextAllowedAt: DateTimeImmutable|null}
     */
    public static function evaluate(
        DateTimeImmutable $now,
        DateTimeZone $zone,
        string $period,
        int $limit,
        int $used,
        int $cooldownMinutes,
        ?DateTimeImmutable $lastCompleted,
        bool $pending,
        int $monthlyBudget,
        int $monthlyTokens,
    ): array {
        if (min($limit, $used, $cooldownMinutes, $monthlyBudget, $monthlyTokens) < 0 || $cooldownMinutes > 525600) {
            throw new InvalidArgumentException('Invalid learner quota values.');
        }
        $bounds = self::bounds($now, $zone, $period);
        // Cooldown is elapsed time, not wall-clock arithmetic across a DST transition.
        $cooldownEnd = null === $lastCompleted ? null : $lastCompleted->setTimestamp($lastCompleted->getTimestamp() + 60 * $cooldownMinutes);
        $reason = null;
        $next = null;
        $quotaReached = $limit > 0 && $used >= $limit;
        $budgetReached = $monthlyBudget > 0 && $monthlyTokens >= $monthlyBudget;
        if ($pending) {
            $reason = 'request_in_progress';
        } elseif ($cooldownMinutes > 0 && null !== $cooldownEnd && $cooldownEnd > $now) {
            $reason = 'cooldown';
            $next = $cooldownEnd;
        } elseif ($quotaReached) {
            $reason = 'quota_exceeded';
            $next = $bounds['end'];
        } elseif ($budgetReached) {
            $reason = 'budget_exhausted';
            $next = self::bounds($now, $zone, 'month')['end'];
        }

        // When several limits apply, do not promise an earlier retry than the known limits allow.
        if (null !== $next) {
            if ($quotaReached && $bounds['end'] > $next) {
                $next = $bounds['end'];
            }
            if ($budgetReached) {
                $budgetEnd = self::bounds($now, $zone, 'month')['end'];
                if ($budgetEnd > $next) {
                    $next = $budgetEnd;
                }
            }
        }

        return [
            'limit' => $limit,
            'used' => $used,
            'remaining' => 0 === $limit ? null : max(0, $limit - $used),
            'periodStart' => $bounds['start'],
            'periodEnd' => $bounds['end'],
            'blockedReason' => $reason,
            'nextAllowedAt' => $next?->setTimezone($zone),
        ];
    }
}
