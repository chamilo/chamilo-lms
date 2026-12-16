<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Announcement;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

use const FILTER_VALIDATE_INT;

/** Pure scheduling and message rules shared by preview and delivery. */
final class TrainingFollowUpPolicy
{
    public const string ENABLED = 'cron_training_follow_up_enabled';
    public const string INTERVAL = 'cron_training_follow_up_interval_days';
    public const string CRITERION = 'cron_training_follow_up_criterion';
    public const string SUBJECT = 'cron_training_follow_up_subject';
    public const string BODY = 'cron_training_follow_up_body';
    public const array DEFAULTS = [
        self::ENABLED => 'false',
        self::INTERVAL => '7',
        self::CRITERION => 'progress',
        self::SUBJECT => 'Training reminder: ((course_name))',
        self::BODY => "Hello ((user_first_name)),\n\nYou have pending training in ((course_name)) (session: ((session_name))). Please visit ((portal_url)) to continue your training.",
    ];

    public const array CRITERIA = ['progress', 'certificate', 'either'];
    public const array TAGS = [
        '((user_first_name))', '((user_last_name))', '((user_complete_name))',
        '((course_name))', '((session_name))', '((session_end_date))',
        '((remaining_days))', '((lp_progress))', '((portal_url))',
    ];

    public static function validate(array $values): int
    {
        $days = filter_var($values[self::INTERVAL] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if (false === $days || !\in_array($values[self::CRITERION] ?? null, self::CRITERIA, true)) {
            throw new InvalidArgumentException('Invalid training follow-up interval or criterion.');
        }
        $subject = $values[self::SUBJECT] ?? '';
        $body = $values[self::BODY] ?? '';
        if (!\is_string($subject) || '' === trim($subject) || \strlen($subject) > 255 || preg_match('/[\x00-\x1f\x7f]/', $subject)
            || !\is_string($body) || '' === trim($body) || \strlen($body) > 20000 || str_contains($body, "\0")) {
            throw new InvalidArgumentException('Invalid training follow-up subject or body.');
        }
        preg_match_all('/\(\([a-zA-Z0-9_]+\)\)/', $subject."\n".$body, $matches);
        if ([] !== array_diff($matches[0], self::TAGS)) {
            throw new InvalidArgumentException('Unknown training follow-up placeholder.');
        }

        return $days;
    }

    public static function utc(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }

    public static function isDue(DateTimeImmutable $start, ?DateTimeImmutable $lastAttempt, ?string $status, int $days, DateTimeImmutable $now): bool
    {
        // An unresolved claim may have reached the transport. Do not retry it automatically.
        if ('claimed' === $status) {
            return false;
        }
        $reference = null !== $lastAttempt && $lastAttempt > $start ? $lastAttempt : $start;

        return $reference->modify('+'.$days.' days') <= $now;
    }

    public static function matches(string $criterion, ?float $progress, ?bool $certificateIssued): bool
    {
        $incomplete = null !== $progress && $progress < 100.0;
        $missingCertificate = false === $certificateIssued;

        return match ($criterion) {
            'progress' => $incomplete,
            'certificate' => $missingCertificate,
            'either' => $incomplete || $missingCertificate,
            default => false,
        };
    }

    /**
     * @param list<int> $paths @param list<array{lp_id: int|string, progress: mixed}> $views
     */
    public static function progress(array $paths, array $views): ?float
    {
        if ([] === $paths) {
            return null;
        }
        $latest = [];
        foreach ($views as $view) {
            $id = (int) $view['lp_id'];
            if (!isset($latest[$id])) {
                $latest[$id] = max(0.0, min(100.0, (float) $view['progress']));
            }
        }
        $sum = 0.0;
        foreach ($paths as $id) {
            $sum += $latest[$id] ?? 0.0;
        }

        return $sum / \count($paths);
    }

    /**
     * Use session-specific links in preference to base-course links. Do not infer
     * completion for a course with exclusively group/user/subscription-restricted LPs.
     *
     * @return list<int>|null
     */
    public static function commonPaths(array $rows, int $sessionId, DateTimeImmutable $now): ?array
    {
        $byPath = [];
        foreach ($rows as $row) {
            $byPath[(int) $row['iid']][] = $row;
        }
        $paths = [];
        foreach ($byPath as $id => $links) {
            $specific = array_filter($links, static fn (array $link): bool => $sessionId === (int) $link['session_id']);
            $effective = [] !== $specific ? $specific : $links;
            $published = false;
            $common = false;
            foreach ($effective as $link) {
                if (2 !== (int) $link['visibility'] || !self::withinDates($link['start_visibility_at'], $link['end_visibility_at'], $now)
                    || !self::withinDates($link['published_on'], $link['expired_on'], $now)) {
                    continue;
                }
                $published = true;
                if (0 === (int) $link['subscribe_users'] && null === $link['group_id'] && null === $link['usergroup_id'] && null === $link['user_id']) {
                    $common = true;
                }
            }
            if ($published && !$common) {
                return null;
            }
            if ($common) {
                $paths[] = $id;
            }
        }

        return $paths;
    }

    public static function withinDates(?string $start, ?string $end, DateTimeImmutable $now): bool
    {
        return (null === $start || '' === $start || self::utc($start) <= $now)
            && (null === $end || '' === $end || self::utc($end) > $now);
    }

    public static function render(string $subject, string $body, array $tags): array
    {
        // Subject values must never introduce mail header control characters.
        $subjectTags = array_map(static fn (string $text): string => preg_replace('/[\x00-\x1f\x7f]/', ' ', $text) ?? '', $tags);

        return [strtr($subject, $subjectTags), strtr($body, $tags)];
    }

    public static function remainingDays(?DateTimeImmutable $end, DateTimeImmutable $now): ?int
    {
        return null === $end ? null : max(0, (int) ceil(($end->getTimestamp() - $now->getTimestamp()) / 86400));
    }
}
