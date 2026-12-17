<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use InvalidArgumentException;

use const ENT_HTML5;
use const ENT_QUOTES;

final class NotificationEventInput
{
    public const ACCOUNT_EXPIRATION = '1';
    public const JUSTIFICATION_EXPIRATION = '2';

    /**
     * @return array{title: string, content: string, link: string, persistent: bool, dayDiff: int, eventType: string, eventId: ?int}
     */
    public static function normalize(array $data): array
    {
        $title = $data['title'] ?? null;
        $content = $data['content'] ?? '';
        $link = $data['link'] ?? '';
        $persistent = $data['persistent'] ?? false;
        $dayDiff = $data['dayDiff'] ?? 0;
        $eventType = $data['eventType'] ?? null;
        $eventId = $data['eventId'] ?? null;
        if (!\is_string($title) || 1 !== preg_match('/\A.{1,255}\z/u', trim($title)) || preg_match('/[\x00-\x1f\x7f]/', $title)
            || strip_tags($title) !== $title || !\is_string($content) || !\is_string($link)
            || !\is_bool($persistent) || !\is_int($dayDiff) || $dayDiff < 0 || $dayDiff > 2147483647
            || !\in_array($eventType, [self::ACCOUNT_EXPIRATION, self::JUSTIFICATION_EXPIRATION], true)
            || (null !== $eventId && (!\is_int($eventId) || $eventId < 0 || $eventId > 2147483647))
            || !self::isSafeLink(trim($link))) {
            throw new InvalidArgumentException('Invalid data');
        }

        return [
            'title' => trim($title),
            'content' => $content,
            'link' => trim($link),
            'persistent' => $persistent,
            'dayDiff' => $dayDiff,
            'eventType' => $eventType,
            'eventId' => $eventId,
        ];
    }

    public static function isSafeLink(string $link): bool
    {
        if ('' === $link) {
            return true;
        }
        if (preg_match('/[\x00-\x20\x7f<>"\']/', $link) || str_contains($link, '\\')
            || str_starts_with($link, '//') || html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $link) {
            return false;
        }
        $parts = parse_url($link);
        if (false === $parts || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (!isset($parts['scheme'])) {
            return !isset($parts['host']);
        }

        return \in_array(strtolower($parts['scheme']), ['http', 'https'], true) && !empty($parts['host']);
    }
}
