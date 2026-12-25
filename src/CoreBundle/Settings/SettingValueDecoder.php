<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Settings;

use const T_ARRAY;
use const T_COMMENT;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_DNUMBER;
use const T_DOC_COMMENT;
use const T_DOUBLE_ARROW;
use const T_LNUMBER;
use const T_STRING;
use const T_WHITESPACE;

/**
 * Decodes the list settings stored as text: JSON, serialize(), "a, b, c" or "array('a' => 1)".
 */
final class SettingValueDecoder
{
    /**
     * @return mixed the decoded array, or the value unchanged when it does not hold a list
     */
    public static function decode(mixed $value): mixed
    {
        if (!\is_string($value) || '' === $value) {
            return $value;
        }

        $decoded = json_decode($value, true);
        if (\is_array($decoded)) {
            return $decoded;
        }

        $decoded = @unserialize($value, ['allowed_classes' => false]);
        if (\is_array($decoded)) {
            return $decoded;
        }

        if (str_contains($value, ',')) {
            return array_values(array_filter(
                array_map('trim', explode(',', $value)),
                static fn (string $item): bool => '' !== $item
            ));
        }

        $trimmed = ltrim($value);
        if (str_starts_with($trimmed, 'array(')) {
            return self::parsePhpArray($trimmed) ?? $value;
        }

        return $value;
    }

    /**
     * Safely parses a legacy PHP array literal (e.g. "array('key' => 'val')") stored in the
     * database without using eval(). Uses token_get_all() which tokenises without executing.
     * Only supports scalar values (string, int, float, bool, null) as keys and values.
     */
    public static function parsePhpArray(string $code): ?array
    {
        $tokens = token_get_all('<?php '.$code.';');
        // Strip T_OPEN_TAG
        array_shift($tokens);

        $result = [];
        $state = 'expect_array'; // states: expect_array, expect_open, expect_key_or_value, expect_arrow, expect_value, expect_comma
        $pendingKey = null;
        $depth = 0;

        $readScalar = static function ($token): mixed {
            if (!\is_array($token)) {
                return null;
            }

            return match ($token[0]) {
                T_LNUMBER => (int) $token[1],
                T_DNUMBER => (float) $token[1],
                T_CONSTANT_ENCAPSED_STRING => substr($token[1], 1, -1), // strip quotes
                T_STRING => match (strtolower($token[1])) {
                    'true' => true,
                    'false' => false,
                    'null' => null,
                    default => null,
                },
                default => null,
            };
        };

        foreach ($tokens as $token) {
            // Skip whitespace and comments
            if (\is_array($token) && \in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $tok = \is_array($token) ? $token[0] : $token;
            $val = \is_array($token) ? $token[1] : $token;

            switch ($state) {
                case 'expect_array':
                    if (T_ARRAY === $tok || (T_STRING === $tok && 'array' === strtolower((string) $val))) {
                        $state = 'expect_open';
                    }

                    break;

                case 'expect_open':
                    if ('(' === $val) {
                        $depth++;
                        $state = 'expect_key_or_value';
                    }

                    break;

                case 'expect_key_or_value':
                    if (')' === $val) {
                        return $result; // empty array or trailing comma
                    }
                    $scalar = $readScalar($token);
                    if (null !== $scalar || (\is_array($token) && T_STRING === $token[0])) {
                        $pendingKey = $scalar;
                        $state = 'expect_arrow';
                    }

                    break;

                case 'expect_arrow':
                    if (T_DOUBLE_ARROW === $tok) {
                        $state = 'expect_value';
                    } elseif (',' === $val || ')' === $val) {
                        // No arrow — positional value
                        $result[] = $pendingKey;
                        $pendingKey = null;
                        $state = ')' === $val ? 'done' : 'expect_key_or_value';
                    }

                    break;

                case 'expect_value':
                    $scalar = $readScalar($token);
                    $result[$pendingKey] = $scalar;
                    $pendingKey = null;
                    $state = 'expect_comma';

                    break;

                case 'expect_comma':
                    if (',' === $val) {
                        $state = 'expect_key_or_value';
                    } elseif (')' === $val) {
                        return $result;
                    }

                    break;

                case 'done':
                    return $result;
            }
        }

        return empty($result) ? null : $result;
    }
}
