<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Symfony\Component\String\Slugger\AsciiSlugger;

use function Symfony\Component\String\u;

/**
 * File names for Content-Disposition download headers.
 *
 * The ASCII fallback used to be made with
 * iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', ...), whose result depends on
 * the iconv library PHP was built with: accented letters are garbled with
 * GNU libiconv ('Evaluation 'el`eve) and names in Greek, Cyrillic or CJK
 * scripts become question marks (glibc) or empty (GNU libiconv). Symfony
 * String transliterates through ICU when ext-intl is available, which is
 * the same on both; without ext-intl it can still fall back to iconv, so
 * this is not a guarantee for every build.
 *
 * Both names are also cleaned up for HeaderUtils::makeDisposition(),
 * which throws when the primary name or the fallback contains a path
 * separator, and when the fallback is not printable ASCII or contains '%'.
 * Stored file names can contain all of those, plus CR/LF and other
 * control characters that must never reach a header.
 */
final class DownloadFilenameHelper
{
    /**
     * Primary (UTF-8) file name for a Content-Disposition header: path
     * separators and control characters removed, everything else kept so
     * browsers show the real name. Falls back to $fallback when the name
     * is null or nothing usable is left.
     */
    public static function primaryFilename(?string $name, string $fallback = 'download'): string
    {
        $clean = self::stripHeaderUnsafe((string) $name);

        if ('' === trim($clean, ' .-')) {
            $fallback = self::stripHeaderUnsafe($fallback);

            return '' !== trim($fallback, ' .-') ? $fallback : 'download';
        }

        return $clean;
    }

    /**
     * ASCII version of a file name, for the filename fallback of a
     * Content-Disposition header. The real (UTF-8) name should still be
     * sent as the primary filename; browsers prefer it. The result only
     * contains printable ASCII, without '%', '/' or '\', as
     * makeDisposition() requires.
     */
    public static function asciiFallback(?string $name, string $fallback = 'download'): string
    {
        // Strip control characters (CR, LF, NUL, DEL, ...) first, so the
        // result does not depend on how transliteration treats them.
        $ascii = (string) u((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $name))->ascii();
        // A fallback must be printable ASCII only, so also drop anything
        // outside that range that transliteration left behind.
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '', $ascii);
        // makeDisposition() refuses these in a fallback.
        $ascii = str_replace(['/', '\\', '%', '"'], '-', $ascii);

        if ('' === trim($ascii, ' .-')) {
            $ascii = str_replace(['/', '\\', '%', '"'], '-', (string) preg_replace('/[^\x20-\x7E]/', '', $fallback));
        }

        return '' !== trim($ascii, ' .-') ? $ascii : 'download';
    }

    public static function slug(string $text, string $fallback = 'resource'): string
    {
        // Parentheses needed: chaining on `new` without them is PHP 8.4+,
        // and composer.json still allows PHP 8.3.
        $slug = (string) (new AsciiSlugger())->slug($text)->lower();

        return '' !== $slug ? $slug : $fallback;
    }

    private static function stripHeaderUnsafe(string $name): string
    {
        $name = str_replace(['/', '\\'], '-', $name);

        return (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
    }
}
