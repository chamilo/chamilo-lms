<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\SkillBadgeImage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const IMAGETYPE_PNG;

final class SkillBadgeImageTest extends TestCase
{
    #[DataProvider('invalidImages')]
    public function testRejectsInvalidImages(string $bytes): void
    {
        $this->expectException(InvalidArgumentException::class);
        SkillBadgeImage::normalize($bytes);
    }

    public static function invalidImages(): iterable
    {
        yield 'empty' => [''];

        yield 'script' => ['<?php echo 1;'];

        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"/>'];

        yield 'oversized payload' => [str_repeat('a', SkillBadgeImage::MAX_BYTES + 1)];

        yield 'GIF' => [base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7')];
    }

    #[DataProvider('invalidStudioImages')]
    public function testRejectsInvalidStudioPayloads(string $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        SkillBadgeImage::fromStudio($data);
    }

    public static function invalidStudioImages(): iterable
    {
        yield ['data:image/svg+xml;base64,PHN2Zy8+'];

        yield ['data:image/png;base64,%%%%'];

        yield ['data:image/png;base64,'];

        yield ['aW52YWxpZA=='];
    }

    public function testPngAndJpegAreReencodedAsPng(): void
    {
        if (!\extension_loaded('gd')) {
            self::markTestSkipped('GD is required.');
        }
        $image = imagecreatetruecolor(200, 200);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 80, 130));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        foreach ([$jpeg, $png, $png.'trailing-data'] as $bytes) {
            $clean = SkillBadgeImage::normalize($bytes);
            self::assertSame(IMAGETYPE_PNG, getimagesizefromstring($clean)[2]);
            self::assertSame(200, getimagesizefromstring($clean)[0]);
            self::assertStringNotContainsString('trailing-data', $clean);
        }
        $studio = SkillBadgeImage::fromStudio('data:image/png;base64,'.base64_encode($png));
        self::assertSame(IMAGETYPE_PNG, getimagesizefromstring($studio)[2]);
        self::assertSame(200, getimagesizefromstring($studio)[0]);
    }

    public function testRejectsExcessiveDimensionsBeforeDecoding(): void
    {
        if (!\extension_loaded('gd')) {
            self::markTestSkipped('GD is required.');
        }
        $image = imagecreatetruecolor(1025, 1);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $this->expectException(InvalidArgumentException::class);
        SkillBadgeImage::normalize($png);
    }
}
