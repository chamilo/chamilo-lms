<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Symfony\Component\String\Slugger\AsciiSlugger;

use function Symfony\Component\String\u;

/**
 * ASCII fallbacks for downloaded file names.
 *
 * The fallback used to be made with iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', ...),
 * whose result depends on the iconv library PHP was built with: accented
 * letters are garbled with GNU libiconv ('Evaluation 'el`eve) and names in
 * Greek, Cyrillic or CJK scripts become question marks (glibc) or empty
 * (GNU libiconv). Symfony String gives the same result with both.
 */
final class DownloadFilenameHelper
{
    /**
     * ASCII version of a file name, for the filename fallback of a
     * Content-Disposition header. The real (UTF-8) name should still be
     * sent as the primary filename; browsers prefer it.
     */
    public static function asciiFallback(string $name, string $fallback = 'download'): string
    {
        $ascii = (string) u($name)->ascii();
        // ResponseHeaderBag::makeDisposition() refuses these in a fallback.
        $ascii = str_replace(['/', '\\', '%', '"'], '-', $ascii);

        if ('' === trim($ascii, ' .-')) {
            return $fallback;
        }

        return $ascii;
    }

    public static function slug(string $text, string $fallback = 'resource'): string
    {
        $slug = (string) (new AsciiSlugger())->slug($text)->lower();

        return '' !== $slug ? $slug : $fallback;
    }
}
