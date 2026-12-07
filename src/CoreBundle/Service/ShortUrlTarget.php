<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service;

use InvalidArgumentException;

/** Only direct, unambiguous destinations within the issuing portal are accepted. */
final class ShortUrlTarget
{
    public static function normalize(string $url, string $baseUrl): string
    {
        if ('' === $url || \strlen($url) > 8192
            || preg_match('/[^\x21-\x7e]/', $url)
            || str_contains($url, '\\')
            || preg_match('/%(?![a-f0-9]{2})|%0[0ad]|%7f/i', $url)
        ) {
            throw new InvalidArgumentException('Invalid link.');
        }

        if ('' !== $baseUrl && str_starts_with($url, $baseUrl)) {
            $url = '/'.substr($url, \strlen($baseUrl));
        }

        $path = substr($url, 0, strcspn($url, '?#'));
        // Disallow encoded path separators, ambiguous dot segments and short-link chains.
        if (!preg_match('~\A/[A-Za-z0-9._/\x7e-]*\z~', $path)
            || str_contains($path, '//')
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)
            || '/s' === strtolower($path) || str_starts_with(strtolower($path), '/s/')
            || preg_match('/[<>"`{}|^]/', $url)
        ) {
            throw new InvalidArgumentException('Only unambiguous links within the current portal are allowed.');
        }

        return $url;
    }
}
