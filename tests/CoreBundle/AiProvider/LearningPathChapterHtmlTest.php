<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\LearningPathChapterHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LearningPathChapterHtmlTest extends TestCase
{
    #[DataProvider('chapterProvider')]
    public function testNormalize(string $content, string $expected): void
    {
        self::assertSame($expected, LearningPathChapterHtml::normalize($content));
    }

    public static function chapterProvider(): iterable
    {
        yield 'HTML fence' => ["```html\n<h1>Chapter</h1>\n```", '<h1>Chapter</h1>'];

        yield 'uppercase and CRLF' => [" \r\n```HTML\r\n<p>Chapter</p>\r\n```\r\n", '<p>Chapter</p>'];

        yield 'unlabelled fence' => ["```\n<p>Chapter</p>\n```", '<p>Chapter</p>'];

        yield 'tilde fence' => ["~~~html\n<p>Chapter</p>\n~~~", '<p>Chapter</p>'];

        yield 'truncated outer fence' => ["```html\n<p>Chapter</p>", '<p>Chapter</p>'];

        yield 'standalone language label' => ["html\n<h1>Chapter</h1>", '<h1>Chapter</h1>'];

        yield 'HTML inside actual markup' => ['<p>html</p><p>HTML is a markup language.</p>', '<p>html</p><p>HTML is a markup language.</p>'];

        yield 'leading HTML prose' => ["html is a markup language\n<p>Chapter</p>", "html is a markup language\n<p>Chapter</p>"];

        yield 'existing code example' => ["<pre>```html\n&lt;p&gt;Example&lt;/p&gt;\n```</pre>", "<pre>```html\n&lt;p&gt;Example&lt;/p&gt;\n```</pre>"];

        yield 'inner code example' => ["```html\n<pre>```html\n&lt;p&gt;Example&lt;/p&gt;\n```</pre>\n```", "<pre>```html\n&lt;p&gt;Example&lt;/p&gt;\n```</pre>"];

        yield 'complete HTML document' => ['<!DOCTYPE html><html><body><p>HTML</p></body></html>', '<!DOCTYPE html><html><body><p>HTML</p></body></html>'];

        yield 'non HTML fence' => ["```php\n<?php echo 'HTML';\n```", "```php\n<?php echo 'HTML';\n```"];

        yield 'longer closing fence' => ["```html\n<p>Chapter</p>\n````", '<p>Chapter</p>'];

        yield 'language label with trailing fence' => ["html\n<p>Chapter</p>\n```", '<p>Chapter</p>'];

        yield 'plain text html alone' => ['html', 'html'];
    }
}
