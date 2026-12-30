<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy\Moodle;

use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Builder\MoodleImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class MoodlePageContentTest extends TestCase
{
    #[DataProvider('pages')]
    public function testThePageHasItsContent(string $fields, string $expected): void
    {
        $file = tempnam(sys_get_temp_dir(), 'page');
        file_put_contents($file, '<activity id="1" modulename="page"><page id="1"><name>Welcome</name>'.$fields.'</page></activity>');
        $import = new MoodleImport();

        $page = (new ReflectionMethod($import, 'readHtmlModule'))->invoke($import, $file, 'page');
        unlink($file);

        $this->assertSame($expected, $page['content']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function pages(): iterable
    {
        yield 'page without summary' => ['<intro></intro><content>The text</content>', 'The text'];

        yield 'page with summary' => ['<intro>Summary</intro><content>The text</content>', 'The text'];

        yield 'label, which has no content' => ['<intro>The label</intro>', 'The label'];
    }
}
