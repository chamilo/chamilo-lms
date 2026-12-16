<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\UserExportFile;
use Chamilo\CoreBundle\Service\Admin\UserExportService;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Reader;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class UserExportFileTest extends TestCase
{
    public function testCsvKeepsCanonicalHeadersAndEscapesFormulas(): void
    {
        $columns = [...UserExportService::COLUMNS, 'custom_field'];
        $row = [42, 'Doe, Jr.', 'Ana "Maria"', 'ana@example.org', 'ana', 'platform', 5, '0009', '+123', '2026-01-02 03:04:05', 0, '2026-12-01 00:00:00', '=1+1'];
        $stream = tmpfile();
        self::assertIsResource($stream);

        try {
            UserExportFile::writeCsv($stream, $columns, [$row], true);
            fflush($stream);
            $reader = Reader::createFromPath(stream_get_meta_data($stream)['uri'], 'r');
            $reader->setHeaderOffset(0);
            self::assertSame($columns, $reader->getHeader());
            $records = iterator_to_array($reader->getRecords(), false);
            self::assertCount(1, $records);
            self::assertSame('Doe, Jr.', $records[0]['LastName']);
            self::assertSame('Ana "Maria"', $records[0]['FirstName']);
            self::assertSame('0009', $records[0]['OfficialCode']);
            self::assertSame("'+123", $records[0]['PhoneNumber']);
            self::assertSame("'=1+1", $records[0]['custom_field']);
            self::assertSame('0', $records[0]['Active']);
            self::assertSame('2026-12-01 00:00:00', $records[0]['ExpiryDate']);
            self::assertArrayNotHasKey('LastLogin', $records[0]);
            self::assertArrayNotHasKey('Password', $records[0]);
        } finally {
            fclose($stream);
        }
    }

    public function testLastLoginColumnIsExplicitlyOptInForEveryFormat(): void
    {
        $service = new UserExportService($this->createStub(EntityManagerInterface::class));
        self::assertSame(['Active', 'ExpiryDate'], \array_slice($service->columns([]), -2));
        self::assertNotContains('LastLogin', $service->columns([]));
        $columns = $service->columns([], true);
        self::assertSame([...UserExportService::COLUMNS, 'LastLogin'], $columns);
        $row = [42, 'Doe', 'Ana', 'ana@example.org', 'ana', 'platform', 5, '0009', '', '2026-01-02 03:04:05', -2, '', '2026-11-01 10:11:12'];
        $stream = tmpfile();
        self::assertIsResource($stream);

        try {
            UserExportFile::writeCsv($stream, $columns, [$row], true);
            rewind($stream);
            self::assertSame($columns, fgetcsv($stream, 0, ',', '"', '\\'));
            $record = fgetcsv($stream, 0, ',', '"', '\\');
            self::assertIsArray($record);
            self::assertSame('-2', $record[10]);
            self::assertSame('', $record[11]);
            self::assertSame('2026-11-01 10:11:12', $record[12]);

            ftruncate($stream, 0);
            rewind($stream);
            UserExportFile::writeXml($stream, $columns, [$row]);
            rewind($stream);
            $content = stream_get_contents($stream);
            self::assertIsString($content);
            $xml = simplexml_load_string($content);
            self::assertNotFalse($xml);
            self::assertSame('-2', (string) $xml->Contact->Active);
            self::assertSame('', (string) $xml->Contact->ExpiryDate);
            self::assertSame('2026-11-01 10:11:12', (string) $xml->Contact->LastLogin);

            UserExportFile::writeXlsx(stream_get_meta_data($stream)['uri'], $columns, [$row], true);
            $workbook = IOFactory::createReader('Xlsx')->load(stream_get_meta_data($stream)['uri']);

            try {
                $sheet = $workbook->getActiveSheet();
                self::assertSame('Active', $sheet->getCell('K1')->getValue());
                self::assertSame('ExpiryDate', $sheet->getCell('L1')->getValue());
                self::assertSame('LastLogin', $sheet->getCell('M1')->getValue());
                self::assertSame('-2', $sheet->getCell('K2')->getValue());
                self::assertSame('2026-11-01 10:11:12', $sheet->getCell('M2')->getValue());
            } finally {
                $workbook->disconnectWorksheets();
            }
        } finally {
            fclose($stream);
        }
    }

    public function testCsvWithoutHeaderAndEmptyExport(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        try {
            UserExportFile::writeCsv($stream, ['UserId'], [[42]], false);
            rewind($stream);
            self::assertSame("42\n", stream_get_contents($stream));
            ftruncate($stream, 0);
            rewind($stream);
            UserExportFile::writeCsv($stream, ['UserId'], [], true);
            rewind($stream);
            self::assertSame("UserId\n", stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testXmlIsWellFormedAndCompatibleWithTheImporter(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        try {
            UserExportFile::writeXml($stream, ['UserId', 'LastName', 'extra_field'], [[42, 'A & B <C>', "x\x01y"]]);
            rewind($stream);
            $content = stream_get_contents($stream);
            self::assertIsString($content);
            $xml = simplexml_load_string($content);
            self::assertNotFalse($xml);
            self::assertSame('Contacts', $xml->getName());
            self::assertSame('42', (string) $xml->Contact->UserId);
            self::assertSame('A & B <C>', (string) $xml->Contact->LastName);
            self::assertSame('xy', (string) $xml->Contact->extra_field);
        } finally {
            fclose($stream);
        }
    }

    public function testInvalidXmlColumnIsRejected(): void
    {
        $this->expectException(BadRequestHttpException::class);
        UserExportFile::validateXmlColumns(['UserId', 'invalid><node']);
    }

    public function testXlsxStoresTextWithoutFormulasOrLostLeadingZeroes(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $file = stream_get_meta_data($stream)['uri'];

        try {
            UserExportFile::writeXlsx($file, ['OfficialCode', 'Name'], [['0009', '=1+1']], true);
            $workbook = IOFactory::createReader('Xlsx')->load($file);

            try {
                $sheet = $workbook->getActiveSheet();
                self::assertSame('OfficialCode', $sheet->getCell('A1')->getValue());
                self::assertSame('0009', $sheet->getCell('A2')->getValue());
                self::assertSame('=1+1', $sheet->getCell('B2')->getValue());
                self::assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            } finally {
                $workbook->disconnectWorksheets();
            }
        } finally {
            fclose($stream);
        }
    }
}
