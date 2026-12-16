<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service;

use Chamilo\CoreBundle\Service\ShortUrlTarget;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShortUrlTargetTest extends TestCase
{
    private const BASE = 'https://portal.example/';

    #[DataProvider('validLinks')]
    public function testValidLinksKeepTheirParameters(string $url, string $expected): void
    {
        self::assertSame($expected, ShortUrlTarget::normalize($url, self::BASE));
    }

    public static function validLinks(): array
    {
        return [
            ['/', '/'],
            ['https://portal.example/', '/'],
            ['/course/13/home?sid=4&gid=0#top', '/course/13/home?sid=4&gid=0#top'],
            ['https://portal.example/main/auth/registration.php?invitation=abc%2B123%3D', '/main/auth/registration.php?invitation=abc%2B123%3D'],
            ['/resources/documents?name=My%20file&value=a%26b', '/resources/documents?name=My%20file&value=a%26b'],
        ];
    }

    #[DataProvider('invalidLinks')]
    public function testUnsafeOrAmbiguousDestinationsAreRejected(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        ShortUrlTarget::normalize($url, self::BASE);
    }

    public static function invalidLinks(): array
    {
        return [
            [''], ['https://other.example/'], ['https://portal.example.evil.example/'],
            ['https://portal.example@evil.example/'], ['http://portal.example/'],
            ['//evil.example/'], ['/\evil.example/'], ['/a/../b'], ['/a/./b'],
            ['/%2f%2fevil.example'], ['/a/%2e%2e/b'], ['/s/0123456789abcdef0123456789abcdef'],
            ['/S/another'], ['javascript:alert(1)'], ['/course?x=%0d%0aLocation:evil'],
            ["/course\r\n"], ['/course?x=%zz'], ['/course?x=hello world'],
            ['https://portal.example//evil.example/'], ['/a//b'], ['/'.str_repeat('x', 8192)],
        ];
    }

    public function testSubdirectoryLinkCannotEscapeItsPortal(): void
    {
        self::assertSame('/course/13?sid=4', ShortUrlTarget::normalize(
            'https://portal.example/chamilo/course/13?sid=4',
            'https://portal.example/chamilo/'
        ));
        $this->expectException(InvalidArgumentException::class);
        ShortUrlTarget::normalize('https://portal.example/outside', 'https://portal.example/chamilo/');
    }
}
