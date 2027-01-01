<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\DownloadFilenameHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Downloaded file names must not depend on the iconv library PHP was built
 * with: with GNU libiconv accented names were garbled and names in other
 * scripts became empty, with glibc they became question marks.
 */
final class DownloadFilenameHelperTest extends TestCase
{
    #[DataProvider('asciiFallbackProvider')]
    public function testAsciiFallback(string $name, string $expected): void
    {
        $this->assertSame($expected, DownloadFilenameHelper::asciiFallback($name));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function asciiFallbackProvider(): iterable
    {
        yield 'accents' => ['Évaluation élève.zip', 'Evaluation eleve.zip'];

        yield 'mixed latin' => ['Ærø ß œ ñ Ł €', 'AEro ss oe n L EUR'];

        yield 'greek' => ['Ελληνικά.zip', 'Ellenika.zip'];

        yield 'cyrillic' => ['Русский.zip', 'Russkij.zip'];

        yield 'cjk' => ['日本語.zip', 'ri ben yu.zip'];

        yield 'plain ascii is unchanged' => ['report 2026.pdf', 'report 2026.pdf'];

        yield 'characters refused in a disposition fallback' => ['a/b\\c%d.zip', 'a-b-c-d.zip'];
    }

    public function testAsciiFallbackUsesFixedNameWhenNothingIsLeft(): void
    {
        $this->assertSame('download', DownloadFilenameHelper::asciiFallback(''));
        $this->assertSame('selected_documents.zip', DownloadFilenameHelper::asciiFallback('...', 'selected_documents.zip'));
    }

    #[DataProvider('slugProvider')]
    public function testSlug(string $text, string $expected): void
    {
        $this->assertSame($expected, DownloadFilenameHelper::slug($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function slugProvider(): iterable
    {
        yield 'accents' => ['Évaluation élève', 'evaluation-eleve'];

        yield 'greek' => ['Ελληνικά', 'ellenika'];

        yield 'cyrillic' => ['Русский', 'russkij'];

        yield 'nothing usable' => ['!!!', 'resource'];
    }
}
