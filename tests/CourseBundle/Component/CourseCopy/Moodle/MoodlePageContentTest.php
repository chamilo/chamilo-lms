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

        yield 'image of the course' => [
            '<content>&lt;img src="@@PLUGINFILE@@/Documents/logo"&gt;</content>',
            '<img src="/document/logo">',
        ];

        // An export made before the fix of the exporters changed the address of a personal file
        // ("/r/document/files/{uuid}/view") into a path of the course; the import must give it back
        yield 'personal file of an older export' => [
            '<content>&lt;img src="@@PLUGINFILE@@/Documents/files/bc95c2f8-63e5-49e0-ae01-194603e79abf/view"&gt;</content>',
            '<img src="/r/document/files/bc95c2f8-63e5-49e0-ae01-194603e79abf/view">',
        ];
    }
}
