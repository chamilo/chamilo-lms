<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use InvalidArgumentException;

/**
 * One extra field condition of the sessions admin grid: the session must have a value of the given extra field
 * that satisfies the operator. Built by the grid code, turned into an EXISTS predicate with bound parameters by
 * SessionManager.
 *
 * Kinds: VALUE compares the stored value (text, textarea...), OPTION compares the stored value of a select field
 * (the value must also be one of the options of the field), TAG matches the tags of the session for that field (the
 * operator is ignored: a tag containing any of the values), ANY only asks for the session to have a value.
 * Several values are only accepted with the LIKE family operators (cn, nc, in, ni) and for TAG.
 */
final class SessionExtraFieldFilter
{
    public const VALUE = 'value';

    public const OPTION = 'option';

    public const TAG = 'tag';

    public const ANY = 'any';

    private const KINDS = [self::VALUE, self::OPTION, self::TAG, self::ANY];

    /**
     * @param list<string> $values
     */
    public function __construct(
        public readonly int $fieldId,
        public readonly string $kind,
        public readonly string $operator = 'cn',
        public readonly array $values = [],
    ) {
        if (!\in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unsupported extra field filter kind "'.$kind.'".');
        }
        if (!\in_array($operator, GridFilter::OPERATORS, true)) {
            throw new InvalidArgumentException('Unsupported grid operator "'.$operator.'".');
        }
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new InvalidArgumentException('Extra field filter values must be strings.');
            }
        }
        if (\count($values) > 1 && \in_array($kind, [self::VALUE, self::OPTION], true) && !\in_array($operator, ['cn', 'nc', 'in', 'ni'], true)) {
            throw new InvalidArgumentException('Several values need a cn, nc, in or ni operator.');
        }
        if ([] === $values && self::ANY !== $kind) {
            throw new InvalidArgumentException('An extra field filter needs a value.');
        }
    }
}
