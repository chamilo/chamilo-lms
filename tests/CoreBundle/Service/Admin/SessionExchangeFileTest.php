<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\SessionExchangeFile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionExchangeFileTest extends TestCase
{
    public function testCsvAndXmlRoundTripPreservesEmptyCoursesAndCoaches(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chamilo-exchange-format-');

        try {
            file_put_contents($file, "SessionName,DateStart,DateEnd,Users,Courses,GeneralTutors\nExample,2027-01-01,2027-02-01,a|b,\"C1[t1,t2][a]|C2[][]|C3\",t1|t2\n");
            $records = SessionExchangeFile::read($file, 'csv');
            self::assertSame(['a', 'b'], $records[0]['users']);
            self::assertSame(['t1', 't2'], $records[0]['coaches']);
            self::assertSame([], $records[0]['courses'][1]['users']);
            self::assertSame(['a', 'b'], $records[0]['courses'][2]['users']);
            $records[0]['fields']['SessionDescription'] = 'A & B <example>';
            foreach (['csv', 'xml'] as $format) {
                $stream = fopen($file, 'wb');

                try {
                    'csv' === $format ? SessionExchangeFile::writeCsv($stream, $records) : SessionExchangeFile::writeXml($stream, $records);
                } finally {
                    fclose($stream);
                }
                $actual = SessionExchangeFile::read($file, $format);
                self::assertSame($records[0]['users'], $actual[0]['users']);
                self::assertSame($records[0]['coaches'], $actual[0]['coaches']);
                self::assertSame($records[0]['courses'], $actual[0]['courses']);
                self::assertSame('A & B <example>', $actual[0]['fields']['SessionDescription']);
            }
        } finally {
            unlink($file);
        }
    }

    public function testClassesAndExplicitXmlDefinitions(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chamilo-exchange-resources-');

        try {
            file_put_contents($file, "SessionName,DateStart,DateEnd,Users,Classes\nExample,,,student,Class 1|Class 2\n");
            $records = SessionExchangeFile::read($file, 'csv');
            self::assertSame(['Class 1', 'Class 2'], $records[0]['classes']);
            self::assertTrue($records[0]['hasUsers']);
            file_put_contents($file, '<Sessions><Users><User><Username>newteacher</Username><Lastname>Example</Lastname><Password> example </Password><Status>teacher</Status></User></Users><Courses><Course><CourseCode>TEST</CourseCode><CourseTeacher>newteacher</CourseTeacher><CourseTitle>Example</CourseTitle></Course></Courses><Session><SessionName>Example</SessionName><DateStart>2027-01-01</DateStart><DateEnd>2027-02-01</DateEnd><Tutor>newteacher</Tutor><Course><CourseCode>TEST</CourseCode></Course></Session></Sessions>');
            $document = SessionExchangeFile::readDocument($file, 'xml', true);
            self::assertSame(' example ', $document['users'][0]['Password']);
            self::assertSame('TEST', $document['courses'][0]['CourseCode']);
            self::assertSame(['newteacher'], $document['records'][0]['coaches']);
            self::assertSame('TEST', $document['records'][0]['courses'][0]['code']);
        } finally {
            unlink($file);
        }
    }

    public function testRejectsResourceDefinitionsAndInvalidCsv(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chamilo-exchange-invalid-');

        try {
            foreach ([
                ['csv', "SessionName,DateStart,DateEnd\nExample,2027-02-30,2027-03-01\n"],
                ['csv', "SessionName,DateStart,DateEnd\n\"Example,,\n"],
                ['xml', '<!DOCTYPE Sessions [<!ENTITY x SYSTEM "file:///etc/passwd">]><Sessions/>'],
                ['xml', '<Sessions><User><Username>test</Username></User></Sessions>'],
                ['xml', '<Sessions><Users><User><Username>test</Username></User></Users><Session><SessionName>Example</SessionName><DateStart/><DateEnd/></Session></Sessions>'],
            ] as [$format, $contents]) {
                file_put_contents($file, $contents);

                try {
                    SessionExchangeFile::read($file, $format);
                    self::fail('Invalid exchange file was accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertNotEmpty($exception->getMessage());
                }
            }
        } finally {
            unlink($file);
        }
    }
}
