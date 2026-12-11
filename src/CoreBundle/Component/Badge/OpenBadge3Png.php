<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Badge;

use InvalidArgumentException;

final class OpenBadge3Png
{
    /**
     * Bake a previously signed credential; the caller must verify its ownership and signature.
     */
    public static function bake(string $png, string $compactJws): string
    {
        if (\strlen($png) > 16777216 || \strlen($compactJws) > 262144
            || !preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $compactJws)) {
            throw new InvalidArgumentException('Invalid badge image or compact credential.');
        }
        OpenBadgePng::validate($png);
        $output = substr($png, 0, 8);
        for ($offset = 8, $size = \strlen($png); $offset < $size; $offset += $length + 12) {
            $length = unpack('N', substr($png, $offset, 4))[1];
            $type = substr($png, $offset + 4, 4);
            $data = substr($png, $offset + 8, $length);
            // Remove any previous OB2/OB3 credentials to avoid exporting another recipient's data.
            if (\in_array($type, ['iTXt', 'tEXt', 'zTXt'], true)
                && \in_array(explode("\0", $data, 2)[0], ['openbadges', 'openbadgecredential'], true)) {
                continue;
            }
            if ('IEND' === $type) {
                $payload = "openbadgecredential\0\0\0\0\0".$compactJws;
                $output .= pack('N', \strlen($payload)).'iTXt'.$payload.pack('N', crc32('iTXt'.$payload));
            }
            $output .= substr($png, $offset, $length + 12);
        }

        return $output;
    }
}
