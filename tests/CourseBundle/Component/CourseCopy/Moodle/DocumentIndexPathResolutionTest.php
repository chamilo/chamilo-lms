<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy\Moodle;

use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Builder\MoodleExport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

final class DocumentIndexPathResolutionTest extends TestCase
{
    public function testPrefersNormalizedWrapperPathOverOriginalDocumentPath(): void
    {
        $export = $this->createExport();

        $doc = new stdClass();
        $doc->path = 'Module 1: Finding Your Way Around Chamilo 3.0';

        $wrap = new stdClass();
        $wrap->path = 'document/Module 1: Finding Your Way Around Chamilo 3.0.html';
        $wrap->obj = $doc;

        $method = (new ReflectionClass($export))->getMethod('resolveDocumentIndexRawPath');
        $method->setAccessible(true);

        self::assertSame(
            'document/Module 1: Finding Your Way Around Chamilo 3.0.html',
            $method->invoke($export, $doc, $wrap)
        );
    }

    public function testFallsBackToDocumentPathWhenWrapperPathIsMissing(): void
    {
        $export = $this->createExport();

        $doc = new stdClass();
        $doc->path = 'document/manual.pdf';

        $wrap = new stdClass();
        $wrap->obj = $doc;

        $method = (new ReflectionClass($export))->getMethod('resolveDocumentIndexRawPath');
        $method->setAccessible(true);

        self::assertSame('document/manual.pdf', $method->invoke($export, $doc, $wrap));
    }

    #[DataProvider('documentPaths')]
    public function testTheIndexKeepsTheNameOfEveryFile(string $path, bool $isFolder, string $expected): void
    {
        $export = $this->createExport();
        $reflection = new ReflectionClass($export);
        $course = new stdClass();
        $course->code = 'ENGLISH101';
        $reflection->getProperty('course')->setValue($export, $course);

        self::assertSame($expected, $reflection->getMethod('normalizeDocumentIndexRelativePath')->invoke($export, $path, $isFolder));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool, 2: string}>
     */
    public static function documentPaths(): iterable
    {
        // The name of a file is never taken for a host or for the folder of the course.
        yield 'name like a host' => ['document/document/report.pdf', false, 'report.pdf'];

        yield 'name with several dots' => ['document/a.b.c.txt', false, 'a.b.c.txt'];

        yield 'name that starts with the code' => ['document/ENGLISH101-guide.pdf', false, 'ENGLISH101-guide.pdf'];

        yield 'name with a space' => ['document/my report.pdf', false, 'my report.pdf'];

        yield 'file in a folder' => ['document/Unit 1/report.pdf', false, 'Unit 1/report.pdf'];

        // The prefixes of the old paths still go away.
        yield 'localhost and code' => ['document/localhost/ENGLISH101/report.pdf', false, 'report.pdf'];

        yield 'numbered localhost' => ['document/localhost-4/ENGLISH101-12/Unit 1/report.pdf', false, 'Unit 1/report.pdf'];

        yield 'domain and code' => ['document/campus.example.org/ENGLISH101/report.pdf', false, 'report.pdf'];

        yield 'address and code' => ['document/127.0.0.1/ENGLISH101/report.pdf', false, 'report.pdf'];

        yield 'folder in the course' => ['document/localhost/ENGLISH101/Unit 1', true, 'Unit 1'];

        yield 'folder of the host' => ['document/localhost', true, ''];

        yield 'folder of the course' => ['document/localhost/ENGLISH101', true, ''];
    }

    private function createExport(): MoodleExport
    {
        $reflection = new ReflectionClass(MoodleExport::class);

        /** @var MoodleExport $export */
        return $reflection->newInstanceWithoutConstructor();
    }
}
