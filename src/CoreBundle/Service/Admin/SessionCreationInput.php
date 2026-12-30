<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Validate the administrative form before entering the session creation lifecycle. */
final class SessionCreationInput
{
    public const array DATE_PAIRS = [
        ['access_start_date', 'access_end_date'],
        ['display_start_date', 'display_end_date'],
        ['coach_access_start_date', 'coach_access_end_date'],
    ];

    public static function parse(array $data, bool $reinscription, bool $replication, array $existingDates = []): array
    {
        $mode = $data['access_mode'] ?? 'dates';
        if (!\in_array($mode, ['dates', 'duration'], true)) {
            throw new InvalidArgumentException('Invalid format');
        }
        $duration = 'duration' === $mode ? self::integer($data['duration'] ?? '', 1, 2147483647) : null;
        $dates = [];
        foreach (self::DATE_PAIRS as [$start, $end]) {
            $dates[$start] = null === $duration ? self::date($data[$start] ?? '') : null;
            $dates[$end] = null === $duration ? self::date($data[$end] ?? '') : null;
            // Editing may retain an unchanged historical date pair (including seconds hidden by the form).
            $unchanged = isset($existingDates[$start], $existingDates[$end])
                && $dates[$start] === str_replace('T', ' ', $existingDates[$start])
                && $dates[$end] === str_replace('T', ' ', $existingDates[$end]);
            if (!$unchanged && null !== $dates[$start] && null !== $dates[$end] && $dates[$start] >= $dates[$end]) {
                throw new InvalidArgumentException('Start date must be before the end date');
            }
        }
        $coaches = $data['coach_ids'] ?? [];
        if (!\is_array($coaches) || !array_is_list($coaches) || \count($coaches) > 100) {
            throw new InvalidArgumentException('Invalid format');
        }
        $coaches = array_values(array_unique(array_map(static fn (mixed $id): int => self::integer($id, 1, 2147483647), $coaches)));

        return $dates + [
            'duration' => $duration,
            'coach_ids' => $coaches,
            'category' => self::optionalInteger($data['session_category'] ?? '', 2147483647) ?? 0,
            'parent' => self::optionalInteger($data['parent_id'] ?? '', 2147483647) ?: null,
            'visibility' => self::integer($data['session_visibility'] ?? 1, 1, 3),
            'status' => self::integer($data['status'] ?? 1, 0, 4),
            'show_description' => self::flag($data['show_description'] ?? '0'),
            'send_subscription_notification' => self::flag($data['send_subscription_notification'] ?? '0'),
            'notify_boss' => self::flag($data['notify_boss'] ?? '0'),
            'days_to_reinscription' => $reinscription ? self::optionalInteger($data['days_to_reinscription'] ?? '', 99999) : null,
            'days_to_new_repetition' => $replication ? self::optionalInteger($data['days_to_new_repetition'] ?? '', 99999) : null,
            'validity_in_days' => $reinscription || $replication ? self::optionalInteger($data['validity_in_days'] ?? '', 365) : null,
            'last_repetition' => ($reinscription || $replication) && self::flag($data['last_repetition'] ?? '0'),
        ];
    }

    public static function integer(mixed $value, int $min, int $max): int
    {
        if ((!\is_int($value) && !\is_string($value)) || !preg_match('/^\d+$/D', (string) $value)) {
            throw new InvalidArgumentException('Invalid format');
        }
        $number = (int) $value;
        if ($number < $min || $number > $max) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $number;
    }

    private static function optionalInteger(mixed $value, int $max): ?int
    {
        return '' === $value || null === $value ? null : self::integer($value, 0, $max);
    }

    private static function flag(mixed $value): bool
    {
        if (!\in_array($value, ['0', '1', 0, 1, false, true], true)) {
            throw new InvalidArgumentException('Invalid format');
        }

        return (bool) $value;
    }

    private static function date(mixed $value): ?string
    {
        if ('' === $value || null === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new InvalidArgumentException('Invalid format');
        }
        $value = str_replace('T', ' ', $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d H:i') !== $value) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $value;
    }
}
