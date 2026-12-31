<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Framework\Container;
use Mpdf\File\LocalContentLoaderInterface;
use Mpdf\Mpdf;
use ReflectionClass;
use Throwable;

use const DIRECTORY_SEPARATOR;
use const FILEINFO_MIME_TYPE;
use const PATHINFO_EXTENSION;
use const PHP_URL_HOST;
use const PHP_URL_PATH;

/**
 * Local asset loader for mPDF (GHSA-grfc-2gmx-p263).
 *
 * mPDF reads every local image, stylesheet or font referenced by the rendered HTML
 * through this single loader. It only serves images, stylesheets and fonts that
 * live inside the portal's own public or cache directories, or that mPDF made; stream wrappers,
 * `..` traversal and any other path are refused (empty content). The stored
 * resources are not there: they have an owner, so an exporter that may show one
 * gives its content as a data URI.
 */
final class SafeMpdfLocalContentLoader implements LocalContentLoaderInterface
{
    private const ALLOWED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'svg', 'css', 'ttf', 'otf', 'woff', 'woff2',
    ];

    /**
     * @var string[]
     */
    private readonly array $allowedDirs;

    /**
     * @param string $mpdfTempDir The "tempDir" of the document, where Mpdf writes the drawings that it makes itself
     */
    public function __construct(string $mpdfTempDir = '')
    {
        $this->allowedDirs = [
            ...self::defaultDirs(),
            ...('' !== $mpdfTempDir ? [$mpdfTempDir.'/mpdf'] : []),
        ];
    }

    /**
     * @param string $path
     */
    public function load($path): string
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
            // Mpdf creates its directory after this object, so the real path is only known here.
            $realDir = realpath($dir);
            if (false !== $realDir && str_starts_with($real, rtrim($realDir, '/\\').DIRECTORY_SEPARATOR)) {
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
     * Read a file of the public directory from its address on this portal, or nothing for any other address.
     */
    public function loadPublicUrl(string $url): string
    {
        try {
            $portal = (array) parse_url((string) api_get_path(WEB_PATH));
        } catch (Throwable) {
            // Without a booted application, only the host of the request is known.
            $portal = [];
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        // Mpdf completes a relative address with the host of the request.
        $requestHost = parse_url('http://'.($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        if ('' === $host || !\in_array($host, [strtolower((string) $requestHost), strtolower((string) ($portal['host'] ?? ''))], true)) {
            return '';
        }

        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $basePath = rtrim((string) ($portal['path'] ?? ''), '/');
        if ('' !== $basePath && str_starts_with($path, $basePath.'/')) {
            $path = substr($path, \strlen($basePath));
        }

        return $this->load(self::projectDir().'/public'.$path);
    }

    /**
     * @return string[]
     */
    private static function defaultDirs(): array
    {
        $project = self::projectDir();

        $dirs = [
            $project.'/public',
            $project.'/app/upload',
            $project.'/app/courses',
            // The icon that Mpdf shows in place of a missing image.
            \dirname((string) (new ReflectionClass(Mpdf::class))->getFileName(), 2).'/data',
        ];

        try {
            $dirs[] = rtrim(Container::getCacheDir(), '/');
        } catch (Throwable) {
            $dirs[] = $project.'/var/cache';
        }

        return $dirs;
    }

    private static function projectDir(): string
    {
        try {
            return rtrim(Container::getProjectDir(), '/');
        } catch (Throwable) {
            return \dirname(__DIR__, 4);
        }
    }
}
