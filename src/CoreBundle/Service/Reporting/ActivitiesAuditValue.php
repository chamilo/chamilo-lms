<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Reporting;

use Throwable;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/** Prepares a bounded, plain-text representation of historical audit payloads. */
final class ActivitiesAuditValue
{
    public const MAX_BYTES = 65536;

    // Search and sort only documented scalar metadata, never serialized or arbitrary payloads.
    public const SEARCHABLE_TYPES = [
        'course_code', 'course_id', 'user_id', 'session_id', 'question_id', 'session_category_id',
        'settings_category', 'settings_variable', 'default_platform_language', 'career_id', 'promotion_id',
        'gradebook_id', 'certificate_id', 'wiki_page_id', 'exercise_id', 'exercise_and_user_id', 'lp_id',
        'exercise_a_q_id', 'exe_id', 'survey_id', 'soc_gr_portal_id', 'resource_node_id', 'resource_link_id',
        'resource_node_id_and_resource_link_id', 'user_field_variable',
    ];

    public const PRIVATE_TYPES = ['validation_token', 'message_data'];

    private const DISPLAY_ONLY_TYPES = ['path', 'new_path', 'plugin_upload', 'plugin_enable', 'plugin_settings_change'];

    private const STRUCTURED_TYPES = ['user_object', 'user_id', 'soc_gr_user_array', 'work_data_array', 'security_file_integrity_scan_result_array', 'ticket_event', 'user_roles'];

    /**
     * Null means that the payload was deliberately withheld, rather than empty.
     */
    public static function format(string $type, string $value, bool $hideIp): ?string
    {
        if (\in_array($type, self::PRIVATE_TYPES, true) || \strlen($value) > self::MAX_BYTES) {
            return null;
        }
        $trimmed = trim($value);
        if ('' === $trimmed) {
            return '';
        }
        $structured = \in_array($type, self::STRUCTURED_TYPES, true) && ('user_id' !== $type);
        if ('{' === $trimmed[0] || '[' === $trimmed[0]) {
            $decoded = json_decode($trimmed, true, 16);
            if (!\is_array($decoded)) {
                return null;
            }
        } elseif ($structured || preg_match('/^(?:a|O|C|R|r):/', $trimmed)) {
            // No object instantiation. Do not strip backslashes or expose a malformed serialized payload.
            try {
                $decoded = @unserialize($trimmed, ['allowed_classes' => false, 'max_depth' => 16]);
            } catch (Throwable) {
                return null;
            }
            if (!\is_array($decoded)) {
                return null;
            }
        } else {
            // Scalar types outside the metadata allowlist may contain credentials or private message bodies.
            if (!\in_array($type, [...self::SEARCHABLE_TYPES, ...self::DISPLAY_ONLY_TYPES], true)
                && !(str_starts_with($type, 'resource_type_') && ctype_digit($trimmed))) {
                return null;
            }

            if (\in_array($type, self::DISPLAY_ONLY_TYPES, true) && preg_match('~[a-z][a-z0-9+.-]*://~i', $trimmed)) {
                return null;
            }

            return self::limit(self::scrub($trimmed, $hideIp));
        }

        if (!\in_array($type, self::STRUCTURED_TYPES, true)) {
            return null;
        }
        if ('user_object' === $type || 'user_id' === $type) {
            // User information may have been recorded by older code without stripping credentials.
            // Keep only the identifiers and labels relevant to the event (and its optional IP).
            if (!array_is_list($decoded)) {
                $decoded = array_intersect_key($decoded, array_flip(['id', 'user_id', 'username', 'firstname', 'lastname', 'firstName', 'lastName', 'status', 'active', 'ip']));
                $decoded = array_filter($decoded, static fn (mixed $value): bool => \is_scalar($value) || null === $value);
            } else {
                $decoded = array_values(array_filter($decoded, static fn (mixed $value): bool => \is_int($value) || (\is_string($value) && ctype_digit($value))));
            }
        }
        $budget = 256;
        $clean = self::cleanArray($decoded, $hideIp, $budget, 0);
        $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return false === $encoded ? null : self::limit($encoded);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function cleanArray(array $data, bool $hideIp, int &$budget, int $depth): array
    {
        $result = [];
        if ($depth >= 8) {
            return $result;
        }
        foreach ($data as $key => $value) {
            if ($budget-- <= 0) {
                break;
            }
            $name = (string) $key;
            if (preg_match('/password|passwd|pwd|secret|token|credential|authorization|cookie|hash|salt|api.?key|private.?key|mailer.?dsn/i', $name)
                || ($hideIp && preg_match('/(?:^|[^a-z])ip(?:[^a-z]|$)|ipaddress|userip|remoteaddr/i', $name))) {
                continue;
            }
            $safeKey = self::scrub($name, $hideIp);
            if (\is_array($value)) {
                $result[$safeKey] = self::cleanArray($value, $hideIp, $budget, $depth + 1);
            } elseif (\is_string($value)) {
                $result[$safeKey] = self::limit(self::scrub($value, $hideIp));
            } elseif (\is_scalar($value) || null === $value) {
                $result[$safeKey] = $value;
            }
            // Objects and resources are never included.
        }

        return $result;
    }

    private static function scrub(string $value, bool $hideIp): string
    {
        $value = preg_replace('~(https?://)[^/\s@]+@~i', '$1[...]@', $value) ?? '';
        $value = preg_replace('/((?:password|passwd|pwd|secret|token|credential|api[_-]?key|authorization)\s*[=:]\s*)[^\s&,;]+/i', '$1[...]', $value) ?? '';
        if ($hideIp) {
            // Mask address-shaped text, including embedded and IPv4-mapped IPv6 addresses.
            $value = preg_replace('/(?:\d{1,3}\.){3}\d{1,3}/', '[...]', $value) ?? '';
            $value = preg_replace('/(?:[0-9a-f]{0,4}:){2,}[0-9a-f]{0,4}(?:%[a-z0-9_.-]+)?/i', '[...]', $value) ?? '';
        }

        return $value;
    }

    private static function limit(string $value): string
    {
        return mb_strlen($value) > 2000 ? mb_substr($value, 0, 1997).'...' : $value;
    }
}
