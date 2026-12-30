<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Composer;

use Chamilo\CoreBundle\Component\Composer\MpdfFontCleanup;
use PHPUnit\Framework\TestCase;

final class MpdfFontCleanupTest extends TestCase
{
    public function testOnlyTheNeededFontsAreKept(): void
    {
        $directory = sys_get_temp_dir().'/'.uniqid('mpdf_fonts_', true);
        mkdir($directory);
        $kept = ['DejaVuSans.ttf', 'DejaVuinfo.txt', 'FreeSerif.ttf', 'GNUFreeFontinfo.txt', 'ocrb10.ttf'];
        foreach ([...$kept, 'Sun-ExtA.ttf', 'Garuda.ttf', 'XB Riyaz.ttf'] as $name) {
            touch($directory.'/'.$name);
        }

        MpdfFontCleanup::cleanDirectory($directory);
        $left = array_map('basename', glob($directory.'/*'));
        array_map('unlink', glob($directory.'/*'));
        rmdir($directory);

        self::assertSame($kept, $left);
    }
}
