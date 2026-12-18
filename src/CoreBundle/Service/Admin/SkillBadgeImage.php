<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use InvalidArgumentException;
use RuntimeException;

use const IMAGETYPE_JPEG;
use const IMAGETYPE_PNG;

final class SkillBadgeImage
{
    // Match the existing Open Badges 3 issuer's PNG limits.
    public const int MAX_BYTES = 4194304;
    public const int MAX_SIDE = 1024;

    public static function fromStudio(string $data): string
    {
        $prefix = 'data:image/png;base64,';
        if (!str_starts_with($data, $prefix) || \strlen($data) > \strlen($prefix) + 4 * (int) ceil(self::MAX_BYTES / 3)) {
            throw new InvalidArgumentException('Invalid badge image');
        }
        $bytes = base64_decode(substr($data, \strlen($prefix)), true);
        if (false === $bytes) {
            throw new InvalidArgumentException('Invalid badge image');
        }

        return self::normalize($bytes, true);
    }

    public static function fromFile(string $path): string
    {
        $bytes = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (false === $bytes) {
            throw new InvalidArgumentException('Invalid badge image');
        }

        return self::normalize($bytes);
    }

    public static function normalize(string $bytes, bool $studio = false): string
    {
        if ('' === $bytes || \strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid badge image');
        }
        $info = @getimagesizefromstring($bytes);
        if (false === $info || !\in_array($info[2], $studio ? [IMAGETYPE_PNG] : [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw new InvalidArgumentException('Invalid badge image');
        }
        if (!\function_exists('imagecreatefromstring')) {
            throw new RuntimeException('GD is required to normalize badge images.');
        }
        $image = @imagecreatefromstring($bytes);
        if (false === $image) {
            throw new InvalidArgumentException('Invalid badge image');
        }
        // Re-encode pixels, not the input file: remove metadata and embedded credentials.
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();

        try {
            $ok = imagepng($image);
            $clean = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !\is_string($clean) || '' === $clean || \strlen($clean) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid badge image');
        }

        return $clean;
    }
}
