<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\DownloadFilenameHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;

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

        yield 'characters refused in a disposition fallback' => ['a/b\c%d.zip', 'a-b-c-d.zip'];

        yield 'control characters are stripped' => ["a\r\nb\x00c\x7Fd.zip", 'abcd.zip'];

        yield 'only control characters' => ["\r\n\x00\x7F", 'download'];
    }

    public function testAsciiFallbackUsesFixedNameWhenNothingIsLeft(): void
    {
        $this->assertSame('download', DownloadFilenameHelper::asciiFallback(''));
        $this->assertSame('download', DownloadFilenameHelper::asciiFallback(null));
        $this->assertSame('selected_documents.zip', DownloadFilenameHelper::asciiFallback('...', 'selected_documents.zip'));
    }

    #[DataProvider('primaryFilenameProvider')]
    public function testPrimaryFilename(?string $name, string $expected): void
    {
        $this->assertSame($expected, DownloadFilenameHelper::primaryFilename($name));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function primaryFilenameProvider(): iterable
    {
        yield 'real utf-8 name is kept' => ['Évaluation élève.zip', 'Évaluation élève.zip'];

        yield 'path separators are replaced' => ['a/b\\c.zip', 'a-b-c.zip'];

        yield 'control characters are stripped' => ["a\r\nb\x00c\x7Fd.zip", 'abcd.zip'];

        yield 'null original name' => [null, 'download'];

        yield 'nothing usable' => ['/...', 'download'];
    }

    /**
     * HeaderUtils::makeDisposition() throws on path separators in either
     * name, and on a fallback that is not printable ASCII or contains
     * '%'. Stored names can contain all of those, so the pair the helper
     * returns must always be accepted.
     */
    #[DataProvider('dispositionProvider')]
    public function testNamesAreAcceptedByMakeDisposition(?string $name): void
    {
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            DownloadFilenameHelper::primaryFilename($name),
            DownloadFilenameHelper::asciiFallback($name)
        );

        $this->assertStringStartsWith('attachment; filename=', $disposition);
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function dispositionProvider(): iterable
    {
        yield 'accents' => ['Évaluation élève.zip'];

        yield 'separators and percent' => ['a/b\\c%d.zip'];

        yield 'header injection attempt' => ["evil.zip\r\nSet-Cookie: x=1"];

        yield 'null and control characters' => ["\x00\x7F"];

        yield 'null original name' => [null];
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
