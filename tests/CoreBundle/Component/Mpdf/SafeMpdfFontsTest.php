<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Composer deletes most of the fonts of mPDF, so a document that names one of them must still be exported.
 */
final class SafeMpdfFontsTest extends TestCase
{
    #[DataProvider('documents')]
    public function testDocumentUsingARemovedFontIsExported(string $html): void
    {
        $pdf = new SafeMpdf(['mode' => 'utf-8', 'tempDir' => sys_get_temp_dir()]);
        $pdf->WriteHTML($html);

        self::assertStringStartsWith('%PDF', $pdf->Output('', 'S'));
    }

    public static function documents(): iterable
    {
        foreach (['sun-exta', 'garuda', 'xbriyaz', 'unbatang'] as $font) {
            yield $font => ['<p style="font-family: '.$font.'">Text</p>'];
        }

        yield 'character outside the basic plane' => ['<p>𠀀 text</p>'];
    }
}
