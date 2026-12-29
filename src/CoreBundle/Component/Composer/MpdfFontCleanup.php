<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Composer;

/**
 * Composer script: mPDF ships about 90 MB of fonts, of which only DejaVu (the default), GNU FreeFont and
 * OCR-B (23 KB, the digits of the barcodes) are kept. SafeMpdf removes the deleted fonts from the list that mPDF knows.
 */
class MpdfFontCleanup
{
    private const array KEPT_PREFIXES = ['DejaVu', 'Free', 'GNUFree', 'ocrb'];

    public static function removeUnusedFonts(): void
    {
        self::cleanDirectory(\dirname(__DIR__, 4).'/vendor/mpdf/mpdf/ttfonts');
    }

    public static function cleanDirectory(string $directory): void
    {
        foreach (glob($directory.'/*') ?: [] as $file) {
            $name = basename($file);
            foreach (self::KEPT_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    continue 2;
                }
            }
            unlink($file);
        }
    }
}
