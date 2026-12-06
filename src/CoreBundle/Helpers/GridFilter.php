<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use InvalidArgumentException;

/**
 * One jqGrid search rule (field, operator, value). Operators: eq ne lt le gt ge bw bn in ni ew en cn nc.
 */
final class GridFilter
{
    public const OPERATORS = ['eq', 'ne', 'lt', 'le', 'gt', 'ge', 'bw', 'bn', 'in', 'ni', 'ew', 'en', 'cn', 'nc'];

    public function __construct(
        public readonly string $field,
        public readonly string $operator,
        public readonly string $value,
    ) {
        if (!\in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException('Unsupported grid operator "'.$operator.'".');
        }
    }
}
