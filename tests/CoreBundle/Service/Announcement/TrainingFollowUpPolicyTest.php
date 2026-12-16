<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Announcement;

use Chamilo\CoreBundle\Service\Announcement\TrainingFollowUpPolicy as Policy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TrainingFollowUpPolicyTest extends TestCase
{
    public function testFirstAndRecurringRemindersRespectTheInterval(): void
    {
        $start = Policy::utc('2026-11-01 09:00:00');
        $first = Policy::utc('2026-11-08 09:00:00');
        self::assertFalse(Policy::isDue($start, null, null, 7, $first->modify('-1 second')));
        self::assertTrue(Policy::isDue($start, null, null, 7, $first));
        self::assertFalse(Policy::isDue($start, $first, 'sent', 7, $first));
        self::assertTrue(Policy::isDue($start, $first, 'sent', 7, $first->modify('+7 days')));
        self::assertFalse(Policy::isDue($start, $first, 'failed', 7, $first->modify('+6 days')));
        self::assertTrue(Policy::isDue($start, $first, 'failed', 7, $first->modify('+7 days')));
        self::assertFalse(Policy::isDue($start, $first, 'claimed', 7, $first->modify('+30 days')));
        self::assertFalse(Policy::isDue($first->modify('+1 day'), $start, 'sent', 7, $first->modify('+7 days')));
    }

    public function testCriteriaDoNotTreatUnknownProgressOrCertificationAsIncomplete(): void
    {
        self::assertFalse(Policy::matches('progress', null, null));
        self::assertTrue(Policy::matches('progress', 0.0, true));
        self::assertFalse(Policy::matches('progress', 100.0, false));
        self::assertTrue(Policy::matches('certificate', 100.0, false));
        self::assertFalse(Policy::matches('certificate', 0.0, null));
        self::assertFalse(Policy::matches('certificate', 0.0, true));
        self::assertTrue(Policy::matches('either', 75.0, true));
        self::assertTrue(Policy::matches('either', null, false));
        self::assertFalse(Policy::matches('either', 100.0, true));
        self::assertFalse(Policy::matches('either', null, null));
    }

    public function testProgressUsesLatestViewsAndCountsUnstartedPaths(): void
    {
        self::assertNull(Policy::progress([], []));
        self::assertSame(0.0, Policy::progress([10, 11], []));
        self::assertSame(40.0, Policy::progress([10, 11], [
            ['lp_id' => 10, 'progress' => 80],
            ['lp_id' => 10, 'progress' => 100],
            ['lp_id' => 99, 'progress' => 100],
        ]));
        self::assertSame(50.0, Policy::progress([10, 11], [['lp_id' => 10, 'progress' => 120], ['lp_id' => 11, 'progress' => -1]]));
    }

    public function testSessionVisibilityOverridesBaseCourseAndRestrictedPathsAreUnknown(): void
    {
        $now = Policy::utc('2026-11-08 09:00:00');
        $base = ['iid' => 10, 'subscribe_users' => 0, 'session_id' => null, 'visibility' => 2, 'start_visibility_at' => null, 'end_visibility_at' => null, 'published_on' => null, 'expired_on' => null, 'group_id' => null, 'usergroup_id' => null, 'user_id' => null];
        self::assertSame([10], Policy::commonPaths([$base], 7, $now));
        self::assertSame([], Policy::commonPaths([$base, array_replace($base, ['session_id' => 7, 'visibility' => 0])], 7, $now));
        self::assertSame([10], Policy::commonPaths([$base, array_replace($base, ['session_id' => 7])], 7, $now));
        self::assertSame([], Policy::commonPaths([array_replace($base, ['published_on' => '2026-11-09'])], 7, $now));
        self::assertSame([], Policy::commonPaths([array_replace($base, ['end_visibility_at' => '2026-11-08 09:00:00'])], 7, $now));
        self::assertNull(Policy::commonPaths([array_replace($base, ['group_id' => 5])], 7, $now));
        self::assertNull(Policy::commonPaths([$base, array_replace($base, ['iid' => 11, 'subscribe_users' => 1])], 7, $now));
    }

    public function testDatesAndLiteralPlaceholderRendering(): void
    {
        $now = Policy::utc('2026-11-08 09:00:00');
        self::assertNull(Policy::remainingDays(null, $now));
        self::assertSame(1, Policy::remainingDays($now->modify('+1 hour'), $now));
        self::assertSame(7, Policy::remainingDays($now->modify('+7 days'), $now));
        self::assertSame(0, Policy::remainingDays($now->modify('-1 day'), $now));
        self::assertTrue(Policy::withinDates('2026-11-08 09:00:00', null, $now));
        self::assertFalse(Policy::withinDates(null, '2026-11-08 09:00:00', $now));
        self::assertSame(['Course A  B', "Course A\r\nB / 7"], Policy::render('Course ((course_name))', 'Course ((course_name)) / ((remaining_days))', ['((course_name))' => "A\r\nB", '((remaining_days))' => '7']));
        self::assertSame(['((remaining_days))', '7'], Policy::render('((course_name))', '((remaining_days))', ['((course_name))' => '((remaining_days))', '((remaining_days))' => '7']));
        self::assertSame(7, Policy::validate(Policy::DEFAULTS));
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        foreach ([
            [Policy::INTERVAL => '0'],
            [Policy::INTERVAL => '366'],
            [Policy::INTERVAL => '2.5'],
            [Policy::CRITERION => 'unknown'],
            [Policy::SUBJECT => "Header\nInjection"],
            [Policy::SUBJECT => ''],
            [Policy::BODY => '((unknown_tag))'],
            [Policy::BODY => str_repeat('x', 20001)],
        ] as $override) {
            try {
                Policy::validate(array_replace(Policy::DEFAULTS, $override));
                self::fail('Invalid configuration was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
