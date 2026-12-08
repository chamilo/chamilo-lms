<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Service\Document\DocumentFormatPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentFormatPolicyTest extends TestCase
{
    #[DataProvider('formats')]
    public function testOnlySameFamilyWithMatchingSafeFilenameIsAllowed(?string $source, ?string $detected, string $name, bool $expected): void
    {
        self::assertSame($expected, DocumentFormatPolicy::accepts($source, $detected, $name));
    }

    public static function formats(): iterable
    {
        yield 'image alternative' => ['image/png', 'image/jpeg', 'small.JPG', true];

        yield 'video alternative' => ['video/mp4', 'video/webm', 'SD.webm', true];

        yield 'audio alternative' => ['audio/x-wav', 'audio/mpeg', '128kbps.mp3', true];

        yield 'same container' => ['video/mp4', 'video/mp4', '360p.mp4', true];

        yield 'normalized MIME' => ['video/mp4; charset=binary', 'VIDEO/MP4', '360p.mp4', true];

        yield 'different family' => ['video/mp4', 'image/jpeg', 'small.jpg', false];

        yield 'HTML disguised as video' => ['video/mp4', 'text/html', 'evil.mp4', false];

        yield 'HTML filename' => ['video/mp4', 'video/mp4', 'evil.html', false];

        yield 'SVG is not a raster format' => ['image/png', 'image/svg+xml', 'image.svg', false];

        yield 'SVG original' => ['image/svg+xml', 'image/png', 'image.png', false];

        yield 'unknown MIME' => ['image/png', null, 'file.png', false];

        yield 'missing source' => [null, 'image/png', 'file.png', false];

        yield 'non-media source' => ['application/pdf', 'application/pdf', 'file.pdf', false];

        yield 'directory traversal' => ['video/mp4', 'video/mp4', '../file.mp4', false];

        yield 'control characters' => ['video/mp4', 'video/mp4', "file\n.mp4", false];
    }
}
