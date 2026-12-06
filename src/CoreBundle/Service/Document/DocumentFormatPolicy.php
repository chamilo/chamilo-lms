<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Document;

use const PATHINFO_EXTENSION;

final class DocumentFormatPolicy
{
    private const array EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'video/mp4' => ['mp4', 'm4v'],
        'video/webm' => ['webm'],
        'video/ogg' => ['ogv'],
        'audio/mpeg' => ['mp3'],
        'audio/mp4' => ['m4a', 'mp4'],
        'audio/x-m4a' => ['m4a'],
        'audio/ogg' => ['ogg', 'oga', 'opus'],
        'audio/wav' => ['wav'],
        'audio/x-wav' => ['wav'],
        'audio/vnd.wave' => ['wav'],
        'audio/flac' => ['flac'],
        'audio/x-flac' => ['flac'],
        'audio/webm' => ['webm'],
    ];

    public static function family(?string $mime): ?string
    {
        $mime = self::normalize($mime);

        return isset(self::EXTENSIONS[$mime]) ? explode('/', $mime, 2)[0] : null;
    }

    public static function compatible(?string $sourceMime, ?string $formatMime): bool
    {
        $family = self::family($sourceMime);

        return null !== $family && $family === self::family($formatMime);
    }

    public static function accepts(?string $sourceMime, ?string $detectedMime, string $filename): bool
    {
        if (!self::compatible($sourceMime, $detectedMime)
            || '' === $filename || \strlen($filename) > 255
            || str_contains($filename, '/') || str_contains($filename, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $filename)
        ) {
            return false;
        }

        return \in_array(
            strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
            self::EXTENSIONS[self::normalize($detectedMime)],
            true
        );
    }

    private static function normalize(?string $mime): string
    {
        return strtolower(trim(explode(';', $mime ?? '', 2)[0]));
    }
}
