<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\Mpdf;

use Mpdf\File\LocalContentLoaderInterface;

/**
 * Local asset loader for mPDF (GHSA-grfc-2gmx-p263).
 *
 * mPDF reads every local image, stylesheet or font referenced by the rendered HTML
 * through this single loader. It only serves images, stylesheets and fonts that
 * live inside the portal's own code, web, course, upload and cache directories;
 * stream wrappers, `..` traversal and any other path are refused (empty content).
 */
final class SafeMpdfLocalContentLoader implements LocalContentLoaderInterface
{
    const ALLOWED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'svg', 'css', 'ttf', 'otf', 'woff', 'woff2',
    ];

    /** @var string[] */
    private $allowedDirs = [];

    /**
     * @param string[]|null $allowedDirs Defaults to the portal's code, web, course, upload and cache directories
     */
    public function __construct(array $allowedDirs = null)
    {
        if (null === $allowedDirs) {
            $allowedDirs = [];
            foreach ([
                SYS_CODE_PATH, SYS_PUBLIC_PATH, SYS_CSS_PATH, SYS_PLUGIN_PATH, SYS_COURSE_PATH,
                SYS_UPLOAD_PATH, SYS_ARCHIVE_PATH, SYS_HOME_PATH,
            ] as $pathType) {
                $allowedDirs[] = api_get_path($pathType);
            }
        }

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
        if ('' === $path || false !== strpos($path, "\0") || false !== strpos($path, '://')) {
            return '';
        }

        $real = realpath($path);
        if (false === $real || !is_file($real)) {
            return '';
        }

        $inside = false;
        foreach ($this->allowedDirs as $dir) {
            if (0 === strpos($real, $dir)) {
                $inside = true;

                break;
            }
        }
        if (!$inside) {
            return '';
        }

        if (!in_array(strtolower(pathinfo($real, PATHINFO_EXTENSION)), self::ALLOWED_EXTENSIONS, true)) {
            // Stored files can have no extension: accept them only when they are images.
            $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
            $mime = $finfo ? finfo_file($finfo, $real) : false;
            if (!is_string($mime) || 0 !== strpos($mime, 'image/')) {
                return '';
            }
        }

        $content = @file_get_contents($real);

        return false === $content ? '' : $content;
    }
}
