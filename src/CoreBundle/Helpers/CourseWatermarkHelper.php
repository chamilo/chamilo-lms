<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Asset;
use InvalidArgumentException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The image printed behind the PDF exports of a course: one per course and access URL.
 */
final readonly class CourseWatermarkHelper
{
    public function __construct(
        private AccessUrlHelper $accessUrlHelper,
        private GlideAssetHelper $glideAssetHelper,
        #[Autowire(service: 'oneup_flysystem.asset_filesystem')]
        private FilesystemOperator $assetFilesystem,
    ) {}

    /**
     * Saves an image of any format GD can read, as PNG.
     */
    public function save(int $courseId, string $content): void
    {
        $image = @imagecreatefromstring($content);
        if (false === $image) {
            throw new InvalidArgumentException('The watermark is not a valid image.');
        }

        // Without this, the transparent parts of a logo become opaque.
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        imagepng($image);
        $path = $this->getPath($courseId);
        $this->assetFilesystem->write($path, (string) ob_get_clean());
        $this->glideAssetHelper->getServer()->deleteCache($path);
    }

    /**
     * Returns false if the course had no watermark.
     */
    public function delete(int $courseId): bool
    {
        if (!$this->exists($courseId)) {
            return false;
        }

        $path = $this->getPath($courseId);
        $this->assetFilesystem->delete($path);
        $this->glideAssetHelper->getServer()->deleteCache($path);

        return true;
    }

    public function getContent(int $courseId): ?string
    {
        return $this->exists($courseId) ? $this->assetFilesystem->read($this->getPath($courseId)) : null;
    }

    public function getUrl(int $courseId): ?string
    {
        if (!$this->exists($courseId)) {
            return null;
        }

        $path = $this->getPath($courseId);

        // The path stays the same when the image is replaced: the date makes browsers load the new one.
        return '/assets/'.$path.'?v='.$this->assetFilesystem->lastModified($path);
    }

    private function exists(int $courseId): bool
    {
        return $this->assetFilesystem->fileExists($this->getPath($courseId));
    }

    private function getPath(int $courseId): string
    {
        $accessUrlId = (int) ($this->accessUrlHelper->getCurrent()?->getId() ?? 0);

        return Asset::WATERMARK.'/course_'.$courseId.'_url_'.$accessUrlId.'.png';
    }
}
