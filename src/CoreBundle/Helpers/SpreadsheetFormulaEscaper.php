<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Stringable;

/**
 * Keep text written to PhpSpreadsheet cells as text.
 * Its default value binder stores any string starting with "=" as a formula,
 * so a value coming from user input would run when the workbook is opened.
 */
final class SpreadsheetFormulaEscaper
{
    /**
     * @return ($value is string ? string : mixed)
     */
    public static function escapeCell(mixed $value): mixed
    {
        if (!\is_string($value) && !$value instanceof Stringable) {
            return $value;
        }

        $text = (string) $value;
        if (\strlen($text) > 1 && '=' === $text[0]) {
            return "'".$text;
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    public static function escapeRow(array $row): array
    {
        return array_map(self::escapeCell(...), $row);
    }
}
