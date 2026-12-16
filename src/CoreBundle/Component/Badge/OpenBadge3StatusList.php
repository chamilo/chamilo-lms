<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Badge;

use InvalidArgumentException;
use RuntimeException;

/** Codec for a single W3C Bitstring Status List v1.0 revocation list. */
final class OpenBadge3StatusList
{
    public const int SIZE = 131072;

    /**
     * @param iterable<int> $revokedIndices
     */
    public static function encode(iterable $revokedIndices): string
    {
        $bytes = str_repeat("\0", intdiv(self::SIZE, 8));
        foreach ($revokedIndices as $index) {
            if (!\is_int($index) || $index < 0 || $index >= self::SIZE) {
                throw new InvalidArgumentException('Invalid revocation index.');
            }
            $offset = intdiv($index, 8);
            $bytes[$offset] = \chr(\ord($bytes[$offset]) | (0x80 >> ($index % 8)));
        }
        $compressed = gzencode($bytes, 9);
        if (false === $compressed) {
            throw new RuntimeException('Could not compress the status list.');
        }

        return 'u'.rtrim(strtr(base64_encode($compressed), '+/', '-_'), '=');
    }
}
