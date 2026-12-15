<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\CourseCsvImportFile;
use Chamilo\CoreBundle\Service\Admin\CourseCsvImportValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CourseCsvImportFileTest extends TestCase
{
    public function testExportedCsvAcceptsEmptyCategoryAndRetainsRecordNumbers(): void
    {
        $rows = $this->read("\xEF\xBB\xBF\"Code\",Title,CourseCategory,CourseCategoryName,Teacher,Language,Users,OtherTeachers\r\nQA001,\"Biology, basics\",,,,en_US,student1,\r\n\r\nQA002,Second,SCI,Science,teacher1|teacher2,english,,\r\n");
        $lines = [];
        $normalized = (new CourseCsvImportValidator())->normalizeRows($rows, $lines);
        self::assertSame([2, 4], $lines);
        self::assertSame('Biology, basics', $normalized[0]['Title']);
        self::assertSame('', $normalized[0]['CourseCategory']);
        self::assertSame('teacher1|teacher2', $normalized[1]['Teacher']);
        self::assertArrayNotHasKey('Users', $normalized[0]);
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
        yield '9144' => ["Code,Title\nQA001,Title\n", 'Missing required CSV column: CourseCategory.'];

        yield 'semicolon' => ["Code;Title;CourseCategory\nQA001;Title;CAT\n", 'Course imports require comma-separated CSV files.'];

        yield 'duplicate header' => ["Code,Title,CourseCategory,Code\nQA001,Title,CAT,QA002\n", 'Empty, invalid or duplicate import field.'];

        yield 'extra values' => ["Code,Title,CourseCategory\nQA001,Title,CAT,extra\n", 'A CSV record contains more values than its header.'];

        yield 'invalid encoding' => ["Code,Title,CourseCategory\nQA001,\xFF,CAT\n", 'The import file contains invalid UTF-8 or binary data.'];
    }

    private function read(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'course-import-');
        self::assertIsString($path);

        try {
            file_put_contents($path, $content);

            return CourseCsvImportFile::read($path);
        } finally {
            unlink($path);
        }
    }
}
