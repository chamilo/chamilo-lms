<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy\Moodle;

use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Activities\LabelExport;
use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Activities\PageExport;
use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Activities\QuizExport;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The HTML of a course can show a file that is not one of its documents, such as a personal file
 * ("/r/document/files/{uuid}/view"). The exporters took the end of that address for the path of a
 * document, and wrote "@@PLUGINFILE@@/Documents/files/{uuid}/view": the image was lost on import,
 * even on the same platform. Such an address must stay as it is.
 */
final class ResourceUrlExportTest extends KernelTestCase
{
    #[DataProvider('exporters')]
    public function testAFileOutsideTheCourseKeepsItsAddress(string $class, string $method): void
    {
        self::bootKernel();

        // No document of the platform has this uuid, like a personal file for the document repository
        $this->assertNull($this->resolve($class, $method, '/r/document/files/11111111-2222-3333-4444-555555555555/view'));
    }

    #[DataProvider('exporters')]
    public function testALegacyDocumentPathIsStillResolved(string $class, string $method): void
    {
        self::bootKernel();

        $this->assertSame('/images/logo.png', $this->resolve($class, $method, '/courses/ABC/document/images/logo.png'));
    }

    /**
     * @return iterable<string, array{0: class-string, 1: string}>
     */
    public static function exporters(): iterable
    {
        yield 'page' => [PageExport::class, 'resolveChamiloDocumentPathFromUrl'];

        yield 'label' => [LabelExport::class, 'resolveChamiloDocumentPathFromUrl'];

        yield 'quiz' => [QuizExport::class, 'resolveQuestionDocumentPathFromUrl'];
    }

    private function resolve(string $class, string $method, string $url): ?string
    {
        $reflection = new ReflectionClass($class);
        $exporter = $reflection->newInstanceWithoutConstructor();

        return $reflection->getMethod($method)->invoke($exporter, $url);
    }
}
