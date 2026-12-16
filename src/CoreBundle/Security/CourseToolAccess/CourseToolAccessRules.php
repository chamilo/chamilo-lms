<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\CourseToolAccess;

use Chamilo\CoreBundle\Entity\ExtraField;
use InvalidArgumentException;
use JsonException;
use stdClass;

use const FILTER_VALIDATE_INT;
use const JSON_THROW_ON_ERROR;

final class CourseToolAccessRules
{
    public const string SETTING = 'tool_access_rules';
    public const array FORUM_TYPES = ['forums', 'forum_categories', 'forum_threads', 'forum_posts', 'forum_attachments'];

    /**
     * @return list<array{course_id: int, tool: string, field: string, operator: string, value: int|string}>
     */
    public static function parse(mixed $raw): array
    {
        if (null === $raw || (\is_string($raw) && '' === trim($raw))) {
            return [];
        }
        if (!\is_string($raw) || \strlen($raw) > 32768) {
            throw new InvalidArgumentException('Invalid course tool access rules.');
        }

        try {
            $rules = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid course tool access rules.', 0, $exception);
        }
        if (!\is_array($rules) || \count($rules) > 100) {
            throw new InvalidArgumentException('Invalid course tool access rules.');
        }

        $result = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof stdClass) {
                throw new InvalidArgumentException('Invalid course tool access rules.');
            }
            $rule = get_object_vars($rule);
            $keys = array_keys($rule);
            sort($keys);
            if (['course_id', 'field', 'operator', 'tool', 'value'] !== $keys
                || !\is_int($rule['course_id']) || $rule['course_id'] <= 0
                || 'forum' !== $rule['tool']
                || !\is_string($rule['field']) || !preg_match('/\Atool_access_[a-z0-9_]{1,243}\z/', $rule['field'])
                || !\in_array($rule['operator'], ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true)
                || (!\is_int($rule['value']) && (!\is_string($rule['value']) || '' === trim($rule['value']) || \strlen($rule['value']) > 255))
                || (!\in_array($rule['operator'], ['eq', 'neq'], true) && !\is_int($rule['value']))
            ) {
                throw new InvalidArgumentException('Invalid course tool access rules.');
            }
            $result[] = [
                'course_id' => $rule['course_id'],
                'tool' => 'forum',
                'field' => $rule['field'],
                'operator' => (string) $rule['operator'],
                'value' => $rule['value'],
            ];
        }

        return $result;
    }

    /**
     * Only private, non-self-editable scalar user fields may be used as trusted inputs.
     */
    public static function supportsField(?ExtraField $field, array $rule): bool
    {
        if (null === $field || ExtraField::USER_FIELD_TYPE !== $field->getItemType()
            || false !== $field->isChangeable() || $field->isVisibleToSelf()) {
            return false;
        }

        if (\is_int($rule['value'])) {
            return ExtraField::FIELD_TYPE_INTEGER === $field->getValueType();
        }

        return \in_array($field->getValueType(), [ExtraField::FIELD_TYPE_TEXT, ExtraField::FIELD_TYPE_RADIO, ExtraField::FIELD_TYPE_SELECT], true);
    }

    /**
     * Missing or invalid values never satisfy a condition, including inequality.
     */
    public static function matches(array $rule, ?string $storedValue): bool
    {
        if (null === $storedValue || '' === trim($storedValue)) {
            return false;
        }
        $expected = $rule['value'];
        if (\is_int($expected)) {
            $actual = filter_var(trim($storedValue), FILTER_VALIDATE_INT);
            if (false === $actual) {
                return false;
            }
        } else {
            $actual = $storedValue;
        }

        return match ($rule['operator']) {
            'eq' => $actual === $expected,
            'neq' => $actual !== $expected,
            'gt' => $actual > $expected,
            'gte' => $actual >= $expected,
            'lt' => $actual < $expected,
            'lte' => $actual <= $expected,
            default => false,
        };
    }
}
