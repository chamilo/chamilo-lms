<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Conference;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;

use const JSON_THROW_ON_ERROR;

final class BbbAnalyticsReport
{
    public const int MAX_BYTES = 5 * 1024 * 1024;
    public const int MAX_ATTENDEES = 5000;
    public const array METRICS = ['chats', 'talks', 'raisehand', 'emojis', 'poll_votes', 'talk_time'];

    /**
     * Normalize the official post-events analytics envelope, not the live dashboard API.
     */
    public static function parse(string $json, string $remoteId, string $internalId): array
    {
        if ('' === $remoteId || '' === $internalId || '' === $json || \strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid analytics input.');
        }

        try {
            $payload = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid analytics JSON.', 0, $exception);
        }
        if (!\is_array($payload) || '1.0' !== ($payload['version'] ?? null)
            || $remoteId !== ($payload['meeting_id'] ?? null)
            || $internalId !== ($payload['internal_meeting_id'] ?? null)) {
            throw new InvalidArgumentException('Analytics meeting identifiers or version do not match.');
        }
        $data = $payload['data'] ?? null;
        if (!\is_array($data) || !\is_array($data['attendees'] ?? null)
            || !array_is_list($data['attendees']) || \count($data['attendees']) > self::MAX_ATTENDEES) {
            throw new InvalidArgumentException('Invalid analytics attendees.');
        }
        if (\in_array($data['metadata']['is_breakout'] ?? null, [true, 'true', 1, '1'], true)) {
            throw new InvalidArgumentException('Breakout reports are not supported.');
        }
        $start = self::date($data['start'] ?? null);
        $finish = self::date($data['finish'] ?? null);
        if ($finish < $start) {
            throw new InvalidArgumentException('Invalid analytics meeting dates.');
        }
        $duration = self::number($data['duration'] ?? null);
        if (null === $duration) {
            throw new InvalidArgumentException('Invalid analytics meeting duration.');
        }
        $attendees = [];
        foreach ($data['attendees'] as $row) {
            if (!\is_array($row) || !\is_bool($row['moderator'] ?? null)) {
                throw new InvalidArgumentException('Invalid analytics attendee.');
            }
            $name = $row['name'] ?? null;
            if (!\is_string($name) || '' === trim($name) || \strlen($name) > 1024) {
                throw new InvalidArgumentException('Invalid analytics attendee name.');
            }
            $time = self::number($row['duration'] ?? null);
            if (null === $time) {
                throw new InvalidArgumentException('Invalid analytics attendee duration.');
            }
            $engagement = $row['engagement'] ?? [];
            if (!\is_array($engagement)) {
                throw new InvalidArgumentException('Invalid analytics engagement.');
            }
            $metrics = [];
            foreach (self::METRICS as $key) {
                $metrics[$key] = self::number($engagement[$key] ?? null);
            }
            // Do not persist raw metadata, external IDs, URLs, poll answers, files or sessions.
            $attendees[] = ['name' => trim($name), 'moderator' => $row['moderator'], 'duration' => $time, 'engagement' => $metrics];
        }

        return ['version' => '1.0', 'start' => $start->format('Y-m-d H:i:s'), 'finish' => $finish->format('Y-m-d H:i:s'), 'duration' => $duration, 'attendees' => $attendees];
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        if (!\is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?: ?(?:Z|[+-]\d{2}:?\d{2}))\z/', $value)) {
            throw new InvalidArgumentException('Invalid analytics timestamp.');
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception $exception) {
            throw new InvalidArgumentException('Invalid analytics timestamp.', 0, $exception);
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (false !== $errors && ($errors['warning_count'] || $errors['error_count'])) {
            throw new InvalidArgumentException('Invalid analytics timestamp.');
        }

        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    private static function number(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }
        if ((!\is_int($value) && !\is_float($value)) || !is_finite((float) $value) || $value < 0 || $value > 2147483647) {
            throw new InvalidArgumentException('Invalid analytics metric.');
        }

        return (int) round($value);
    }
}
