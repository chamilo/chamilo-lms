<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\CourseUserImportFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CourseUserImportFileTest extends TestCase
{
    public function testQuotedHeaderBomAndBlankRecords(): void
    {
        $rows = $this->read("\xEF\xBB\xBF\"UserName\",CourseCode,Status,Note\r\n\"student\",QA001,5,\"a, b\r\nc\"\r\n\r\ntrainer,QA001,1,\"a \"\"quote\"\"\"\r\n");
        self::assertCount(3, $rows);
        self::assertSame('student', $rows[0]['UserName']);
        self::assertSame("a, b\r\nc", $rows[0]['Note']);
        self::assertSame('', $rows[1]['UserName']);
        self::assertSame('a "quote"', $rows[2]['Note']);
    }

    #[DataProvider('invalidFiles')]
    public function testRejectsMalformedFiles(string $content, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->read($content);
    }

    public static function invalidFiles(): iterable
    {
        yield 'missing header' => ["UserName,CourseCode\nstudent,QA001\n", 'Missing required CSV column: Status.'];

        yield 'semicolon' => ["UserName;CourseCode;Status\nstudent;QA001;5\n", 'Course user imports require comma-separated CSV files.'];

        yield 'duplicate header' => ["UserName,CourseCode,Status,Status\nstudent,QA001,5,1\n", 'Empty, invalid or duplicate import field.'];

        yield 'extra field' => ["UserName,CourseCode,Status\nstudent,QA001,5,extra\n", 'A CSV record contains more values than its header.'];

        yield 'unclosed quote' => ["UserName,CourseCode,Status,Note\nstudent,QA001,5,\"unclosed\nstudent,QA002,5,\n", 'Invalid CSV quoting or line ending.'];

        yield 'quote in bare field' => ["UserName,CourseCode,Status\nstud\"ent,QA001,5\n", 'Invalid CSV quoting or line ending.'];

        yield 'invalid utf8' => ["UserName,CourseCode,Status\n\xFF,QA001,5\n", 'The import file contains invalid UTF-8 or binary data.'];

        yield 'too many records' => ["UserName,CourseCode,Status\n".str_repeat("student,QA001,5\n", 5001), 'The import file contains more than 5000 enrollment records.'];
    }

    private function read(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'course-user-import-');
        self::assertIsString($path);

        try {
            file_put_contents($path, $content);

            return CourseUserImportFile::read($path);
        } finally {
            unlink($path);
        }
    }
}
