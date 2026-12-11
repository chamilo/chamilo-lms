<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

final class UserExportFile
{
    /**
     * @param list<string> $columns
     */
    public static function validateXmlColumns(array $columns): void
    {
        foreach ($columns as $column) {
            if (1 !== preg_match('/^[\p{L}_][\p{L}\p{N}_.-]*$/uD', $column)) {
                throw new BadRequestHttpException('An extra field name is not valid for XML export.');
            }
        }
    }

    /**
     * @param resource                   $stream
     * @param list<string>               $columns
     * @param iterable<list<string|int>> $rows
     */
    public static function writeCsv($stream, array $columns, iterable $rows, bool $header): void
    {
        if ($header && false === fputcsv($stream, CsvFormulaEscaper::escapeRow($columns), ',', '"', '\\')) {
            throw new RuntimeException('Unable to write CSV header.');
        }
        foreach ($rows as $row) {
            if (false === fputcsv($stream, CsvFormulaEscaper::escapeRow($row), ',', '"', '\\')) {
                throw new RuntimeException('Unable to write CSV row.');
            }
        }
    }

    /**
     * @param resource                   $stream
     * @param list<string>               $columns
     * @param iterable<list<string|int>> $rows
     */
    public static function writeXml($stream, array $columns, iterable $rows): void
    {
        self::validateXmlColumns($columns);
        self::write($stream, '<?xml version="1.0" encoding="UTF-8"?>'."\n<Contacts>\n");
        foreach ($rows as $row) {
            self::write($stream, "  <Contact>\n");
            foreach ($columns as $index => $column) {
                $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) ($row[$index] ?? '')) ?? '';
                self::write($stream, '    <'.$column.'>'.htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8').'</'.$column.">\n");
            }
            self::write($stream, "  </Contact>\n");
        }
        self::write($stream, "</Contacts>\n");
    }

    /**
     * @param list<string>               $columns
     * @param iterable<list<string|int>> $rows
     */
    public static function writeXlsx(string $destination, array $columns, iterable $rows, bool $header): void
    {
        if (\count($columns) > 16384) {
            throw new BadRequestHttpException('Excel column limit exceeded. Use CSV instead.');
        }

        $workbook = new Spreadsheet();

        try {
            $sheet = $workbook->getActiveSheet();
            $rowNumber = 1;
            if ($header) {
                foreach ($columns as $index => $column) {
                    $sheet->setCellValueExplicit([$index + 1, $rowNumber], $column, DataType::TYPE_STRING);
                }
                ++$rowNumber;
            }
            foreach ($rows as $row) {
                if ($rowNumber > 1048576) {
                    throw new RuntimeException('Excel row limit exceeded. Use CSV instead.');
                }
                foreach ($row as $index => $value) {
                    // Explicit strings preserve leading zeroes and prevent formula execution.
                    $sheet->setCellValueExplicit([$index + 1, $rowNumber], (string) $value, DataType::TYPE_STRING);
                }
                ++$rowNumber;
            }
            (new Xlsx($workbook))->save($destination);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    /**
     * @param resource $stream
     */
    private static function write($stream, string $value): void
    {
        if (\strlen($value) !== fwrite($stream, $value)) {
            throw new RuntimeException('Unable to write XML export.');
        }
    }
}
