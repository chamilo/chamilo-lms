<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use const IMAGETYPE_PNG;

/**
 * Convert a stored signature into a bounded, locally generated PNG for PDF rendering.
 * Never pass an untrusted URL, SVG or arbitrary stored HTML to the PDF engine.
 */
final class AttendanceSignatureImage
{
    private const string PREFIX = 'data:image/png;base64,';
    private const int MAX_LENGTH = 65535;
    private const int MAX_SIDE = 4096;
    private const int MAX_PIXELS = 2000000;
    private const int WIDTH = 320;
    private const int HEIGHT = 120;

    public static function toDataUri(?string $signature): ?string
    {
        if (null === $signature || \strlen($signature) > self::MAX_LENGTH || !str_starts_with($signature, self::PREFIX)) {
            return null;
        }
        $encoded = substr($signature, \strlen(self::PREFIX));
        if (!preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/D', $encoded)) {
            return null;
        }
        $data = base64_decode($encoded, true);
        if (false === $data || !str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return null;
        }
        $size = @getimagesizefromstring($data);
        if (false === $size || IMAGETYPE_PNG !== $size[2]) {
            return null;
        }
        [$width, $height] = $size;
        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            return null;
        }
        $source = @imagecreatefromstring($data);
        if (false === $source) {
            return null;
        }
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if (false === $image) {
            return null;
        }
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $scale = min(self::WIDTH / $width, self::HEIGHT / $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        imagecopyresampled(
            $image,
            $source,
            intdiv(self::WIDTH - $targetWidth, 2),
            intdiv(self::HEIGHT - $targetHeight, 2),
            0,
            0,
            $targetWidth,
            $targetHeight,
            $width,
            $height,
        );

        ob_start();

        try {
            if (!imagepng($image)) {
                return null;
            }
            $png = ob_get_contents();

            return false === $png ? null : self::PREFIX.base64_encode($png);
        } finally {
            ob_end_clean();
        }
    }
}
