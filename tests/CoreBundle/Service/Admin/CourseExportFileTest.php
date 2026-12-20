<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\CourseCsvImportValidator;
use Chamilo\CoreBundle\Service\Admin\CourseExportFile;
use Chamilo\CoreBundle\Service\Admin\CourseExportService;
use Chamilo\CoreBundle\Service\Admin\UserExportFile;
use League\Csv\Reader;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;

final class CourseExportFileTest extends TestCase
{
    public function testCsvHasEightAlignedColumnsAndAnImportableCategorizedRow(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        try {
            $row = ['QAEXP', 'Course, "quoted"; title', 'LANG', 'Languages', 'trainer1|trainer2', 'en_US', 'learner', 'trainer1|trainer2'];
            UserExportFile::writeCsv($stream, CourseExportService::COLUMNS, [$row, ['0009', '=1+1', '', '', '', 'en_US', '', '']], true);
            fflush($stream);
            $reader = Reader::createFromPath(stream_get_meta_data($stream)['uri'], 'r');
            $reader->setHeaderOffset(0);
            self::assertSame(CourseExportService::COLUMNS, $reader->getHeader());
            $records = iterator_to_array($reader->getRecords(), false);
            self::assertCount(2, $records);
            self::assertSame($row, array_values($records[0]));
            self::assertSame('0009', $records[1]['Code']);
            self::assertSame("'=1+1", $records[1]['Title']);
            self::assertSame('', $records[1]['CourseCategory']);
            $normalized = (new CourseCsvImportValidator())->normalizeRows([$records[0]]);
            self::assertSame('LANG', $normalized[0]['CourseCategory']);
            self::assertSame('trainer1|trainer2', $normalized[0]['Teacher']);
        } finally {
            fclose($stream);
        }
    }

    public function testXmlIsWellFormedForMultipleCoursesAndEscapesText(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        try {
            CourseExportFile::writeXml($stream, [
                ['QA1', 'A & B <C>', 'CAT', 'A & B', 'teacher', 'en_US', 'learner', 'teacher'],
                ['QA2', 'Second', '', '', '', 'fr_FR', '', ''],
            ]);
            rewind($stream);
            $xml = simplexml_load_string(stream_get_contents($stream));
            self::assertNotFalse($xml);
            self::assertSame('courses', $xml->getName());
            self::assertCount(2, $xml->item);
            self::assertSame('QA1', (string) $xml->item[0]->code);
            self::assertSame('A & B <C>', (string) $xml->item[0]->title);
            self::assertSame('CAT', (string) $xml->item[0]->category_code);
            self::assertSame('teacher', (string) $xml->item[0]->tutor_name);
            self::assertSame('', (string) $xml->item[1]->category_code);
            self::assertCount(8, $xml->item[0]->children());
        } finally {
            fclose($stream);
        }
    }

    public function testXlsxKeepsCodesAndFormulaLikeTitlesAsText(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $file = stream_get_meta_data($stream)['uri'];

        try {
            UserExportFile::writeXlsx($file, CourseExportService::COLUMNS, [['0009', '=1+1', 'CAT', 'Category', 'teacher', 'en_US', 'learner', 'teacher']], true);
            $workbook = IOFactory::createReader('Xlsx')->load($file);

            try {
                $sheet = $workbook->getActiveSheet();
                self::assertSame('OtherTeachers', $sheet->getCell('H1')->getValue());
                self::assertSame('0009', $sheet->getCell('A2')->getValue());
                self::assertSame('=1+1', $sheet->getCell('B2')->getValue());
                self::assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
                self::assertSame('teacher', $sheet->getCell('E2')->getValue());
                self::assertSame('en_US', $sheet->getCell('F2')->getValue());
            } finally {
                $workbook->disconnectWorksheets();
            }
        } finally {
            fclose($stream);
        }
    }
}
