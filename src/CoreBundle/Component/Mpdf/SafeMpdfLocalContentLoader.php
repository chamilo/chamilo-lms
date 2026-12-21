<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Framework\Container;
use Mpdf\File\LocalContentLoaderInterface;
use Throwable;

use const DIRECTORY_SEPARATOR;
use const FILEINFO_MIME_TYPE;

/**
 * Local asset loader for mPDF (GHSA-grfc-2gmx-p263).
 *
 * mPDF reads every local image, stylesheet or font referenced by the rendered HTML
 * through this single loader. It only serves images, stylesheets and fonts that
 * live inside the portal's own public, upload or cache directories; stream
 * wrappers, `..` traversal and any other path are refused (empty content).
 */
final class SafeMpdfLocalContentLoader implements LocalContentLoaderInterface
{
    private const ALLOWED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'svg', 'css', 'ttf', 'otf', 'woff', 'woff2',
    ];

    /** @var string[] */
    private array $allowedDirs = [];

    /**
     * @param string[]|null $allowedDirs Defaults to the portal's public, upload and cache directories
     */
    public function __construct(?array $allowedDirs = null)
    {
        $allowedDirs ??= self::defaultDirs();

        foreach ($allowedDirs as $dir) {
            $real = realpath((string) $dir);
            if (false !== $real) {
                $this->allowedDirs[] = rtrim($real, '/\\').DIRECTORY_SEPARATOR;
            }
        }
    }

    public function load($path)
    {
        $path = (string) $path;
        if ('' === $path || str_contains($path, "\0") || str_contains($path, '://')) {
            return '';
        }

        $real = realpath($path);
        if (false === $real || !is_file($real)) {
            return '';
        }

        $inside = false;
        foreach ($this->allowedDirs as $dir) {
            if (str_starts_with($real, $dir)) {
                $inside = true;

                break;
            }
        }
        if (!$inside) {
            return '';
        }

        if (!\in_array(strtolower(pathinfo($real, PATHINFO_EXTENSION)), self::ALLOWED_EXTENSIONS, true)) {
            // Stored resources can have no extension: accept them only when they are images.
            $mime = \function_exists('finfo_open') && ($finfo = finfo_open(FILEINFO_MIME_TYPE))
                ? finfo_file($finfo, $real)
                : false;
            if (!\is_string($mime) || !str_starts_with($mime, 'image/')) {
                return '';
            }
        }

        $content = @file_get_contents($real);

        return false === $content ? '' : $content;
    }

    /**
     * @return string[]
     */
    private static function defaultDirs(): array
    {
        try {
            $project = rtrim(Container::getProjectDir(), '/');
        } catch (Throwable) {
            $project = \dirname(__DIR__, 4);
        }

        $dirs = [$project.'/public', $project.'/var/upload', $project.'/app/upload', $project.'/app/courses'];

        try {
            $dirs[] = rtrim(Container::getCacheDir(), '/');
        } catch (Throwable) {
            $dirs[] = $project.'/var/cache';
        }

        return $dirs;
    }
}
