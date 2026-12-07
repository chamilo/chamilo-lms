<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\SpreadsheetFormulaEscaper;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

/**
 * PhpSpreadsheet stores a string starting with "=" as a formula, which runs when the
 * workbook is opened. Every other value lands in a typed cell that is never evaluated,
 * so it must reach the workbook unchanged: a prefix there only shows a stray apostrophe.
 */
final class SpreadsheetFormulaEscaperTest extends TestCase
{
    public function testFormulasAreStoredAsText(): void
    {
        foreach (['=1+1', '=HYPERLINK("https://example.invalid", "click")', '=cmd|\' /C calc\'!A0'] as $formula) {
            $cell = $this->writeCell($formula);

            self::assertSame(DataType::TYPE_STRING, $cell->getDataType(), $formula);
            self::assertSame("'".$formula, $cell->getValue());
        }
    }

    public function testValuesThatAreNeverFormulasAreLeftUnchanged(): void
    {
        foreach (['-', '-5', '-5%', '+1', '@user', ' =1+1', '=', '', 'Ivan', 7, 2.5, null] as $value) {
            self::assertSame($value, SpreadsheetFormulaEscaper::escapeCell($value));
            self::assertNotSame(DataType::TYPE_FORMULA, $this->writeCell($value)->getDataType());
        }
    }

    public function testEscapeRowKeepsKeys(): void
    {
        self::assertSame(
            ['name' => "'=1+1", 'score' => 10],
            SpreadsheetFormulaEscaper::escapeRow(['name' => '=1+1', 'score' => 10])
        );
    }

    private function writeCell(mixed $value): Cell
    {
        $sheet = (new Spreadsheet())->getActiveSheet();
        $sheet->setCellValue('A1', SpreadsheetFormulaEscaper::escapeCell($value));

        return $sheet->getCell('A1');
    }
}
