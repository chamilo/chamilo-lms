<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CommonFile;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\CommonFileRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;
use Throwable;

use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;
use const PHP_URL_HOST;

/**
 * Stores, serves and inlines the common files: the public files of an access URL, kept in the asset
 * storage under common/<URL id>/ (var/upload/assets/common/<URL id>/ with the local storage).
 */
final readonly class CommonFileHelper
{
    public const string CATEGORY = 'common';

    /**
     * Extension => MIME types its content may have. SVG, HTML and every other type that a browser
     * may run as a script on the platform's domain are refused.
     */
    public const array ALLOWED_TYPES = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
    ];

    /**
     * Types shown in the browser; every other allowed type is always downloaded.
     */
    private const array INLINE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf'];

    private const array IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

    public function __construct(
        private FilesystemOperator $assetFilesystem,
        private CommonFileRepository $repository,
        private EntityManagerInterface $entityManager,
        private GlideAssetHelper $glide,
    ) {}

    public static function folderOf(int $urlId): string
    {
        return self::CATEGORY.'/'.$urlId;
    }

    public static function isInlineFileName(string $fileName): bool
    {
        return \in_array(self::extensionOf($fileName), self::INLINE_EXTENSIONS, true);
    }

    public static function isImageFileName(string $fileName): bool
    {
        return \in_array(self::extensionOf($fileName), self::IMAGE_EXTENSIONS, true);
    }

    public function getPublicPath(CommonFile $file): string
    {
        return '/assets/'.self::folderOf((int) $file->getUrl()->getId()).'/'.$file->getFileName();
    }

    /**
     * @throws InvalidArgumentException when the file type is not allowed
     * @throws FilesystemException
     */
    public function create(UploadedFile $upload, AccessUrl $url, ?User $creator): CommonFile
    {
        $extension = $this->checkUpload($upload);

        $file = (new CommonFile())
            ->setUrl($url)
            ->setTitle($this->defaultTitle($upload))
            ->setFileName(self::storedFileName($upload->getClientOriginalName(), $extension))
            ->setCreator($creator)
        ;

        $this->write($file, $upload);
        $this->entityManager->persist($file);
        $this->entityManager->flush();

        return $file;
    }

    /**
     * Puts a new content behind the same public address, so every content using the file shows the new one.
     *
     * @throws InvalidArgumentException when the type is not allowed or differs from the current one
     * @throws FilesystemException
     */
    public function replace(CommonFile $file, UploadedFile $upload): void
    {
        $extension = $this->checkUpload($upload);
        if ($extension !== self::extensionOf($file->getFileName())) {
            throw new InvalidArgumentException('The new file must have the same type as the file it replaces.');
        }

        $this->write($file, $upload);
        // The resized copies of the previous image must not be served any longer.
        $this->glide->getServer()->deleteCache($this->storagePath($file));
        $file->setUpdatedAt(new DateTime());
        $this->entityManager->flush();
    }

    /**
     * @throws FilesystemException
     */
    public function delete(CommonFile $file): void
    {
        $path = $this->storagePath($file);
        if ($this->assetFilesystem->fileExists($path)) {
            $this->assetFilesystem->delete($path);
        }
        $this->glide->getServer()->deleteCache($path);

        $this->entityManager->remove($file);
        $this->entityManager->flush();
    }

    /**
     * Replaces the addresses of the common files in an HTML text by the files themselves, as data
     * URIs, so that a PDF renderer shows them without an HTTP request.
     *
     * The files of every URL are replaced, since a content such as a system template is used on
     * all of them: a relative address, or an absolute one on one of the given hosts. Any other
     * address is left for the renderer.
     *
     * @param string[] $hosts
     */
    public function inlineForPdf(string $html, array $hosts): string
    {
        if (!str_contains($html, '/assets/'.self::CATEGORY.'/')) {
            return $html;
        }

        $hosts = array_map('strtolower', $hosts);
        $cache = [];

        return preg_replace_callback(
            '~(?:https?://[^/\s"\'()<>]+)?/assets/'.self::CATEGORY.'/(\d+)/([A-Za-z0-9._-]+)~i',
            function (array $matches) use ($hosts, &$cache): string {
                if (!self::isImageFileName($matches[2])) {
                    return $matches[0];
                }

                $host = parse_url($matches[0], PHP_URL_HOST);
                if (\is_string($host) && !\in_array(strtolower($host), $hosts, true)) {
                    return $matches[0];
                }

                $path = self::folderOf((int) $matches[1]).'/'.$matches[2];
                if (!\array_key_exists($path, $cache)) {
                    $cache[$path] = $this->readAsDataUri($path, $matches[2]);
                }

                return $cache[$path] ?? $matches[0];
            },
            $html
        ) ?? $html;
    }

    /**
     * The hosts of all the URLs of the platform: an absolute address of a common file on any of
     * them points to this storage.
     *
     * @return string[]
     */
    public function getPlatformHosts(): array
    {
        $urls = $this->entityManager->createQueryBuilder()
            ->select('u.url')
            ->from(AccessUrl::class, 'u')
            ->getQuery()
            ->getSingleColumnResult()
        ;

        $hosts = [];
        foreach ($urls as $url) {
            $host = parse_url((string) $url, PHP_URL_HOST);
            if (\is_string($host) && '' !== $host) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    /**
     * Whether the path of a request to /assets/... is a common file. Every URL serves the files of
     * all of them, as the contents that use them, such as the system templates, are shared.
     */
    public static function isServablePath(string $filePath): bool
    {
        return 1 === preg_match('~^'.self::CATEGORY.'/\d+/[A-Za-z0-9._-]+$~', $filePath)
            && \array_key_exists(self::extensionOf($filePath), self::ALLOWED_TYPES);
    }

    private static function extensionOf(string $fileName): string
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    }

    private function storagePath(CommonFile $file): string
    {
        return self::folderOf((int) $file->getUrl()->getId()).'/'.$file->getFileName();
    }

    /**
     * @throws FilesystemException
     */
    private function write(CommonFile $file, UploadedFile $upload): void
    {
        $stream = fopen($upload->getPathname(), 'r');
        if (false === $stream) {
            throw new InvalidArgumentException('The file could not be read.');
        }

        try {
            $this->assetFilesystem->writeStream($this->storagePath($file), $stream);
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }

        $file
            ->setMimeType((string) $upload->getMimeType())
            ->setSize((int) $upload->getSize())
        ;
    }

    /**
     * @return string the extension of the file
     */
    private function checkUpload(UploadedFile $upload): string
    {
        if (!$upload->isValid()) {
            throw new InvalidArgumentException($upload->getErrorMessage());
        }

        $extension = self::extensionOf($upload->getClientOriginalName());
        $mimeType = (string) $upload->getMimeType();
        if (!isset(self::ALLOWED_TYPES[$extension]) || !\in_array($mimeType, self::ALLOWED_TYPES[$extension], true)) {
            throw new InvalidArgumentException('This type of file is not allowed in the common files.');
        }

        return $extension;
    }

    private function defaultTitle(UploadedFile $upload): string
    {
        $title = trim(pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME));

        return mb_substr('' === $title ? $upload->getClientOriginalName() : $title, 0, 255);
    }

    /**
     * A common file is public: a random UUID in front of its name, as for the pictures of the
     * system templates, keeps its address from being guessed from the name of the file, and
     * makes it unique.
     */
    private static function storedFileName(string $originalName, string $extension): string
    {
        $base = (new AsciiSlugger())->slug(pathinfo($originalName, PATHINFO_FILENAME))->lower()->toString();

        // The column holds 190 characters: the UUID and its dash take 37, the extension up to 5.
        return Uuid::v4()->toRfc4122().'-'.substr('' === $base ? 'file' : $base, 0, 140).'.'.$extension;
    }

    private function readAsDataUri(string $path, string $fileName): ?string
    {
        try {
            if (!$this->assetFilesystem->fileExists($path)) {
                return null;
            }

            $content = $this->assetFilesystem->read($path);
        } catch (Throwable) {
            return null;
        }

        $mimeType = self::ALLOWED_TYPES[self::extensionOf($fileName)][0];

        return 'data:'.$mimeType.';base64,'.base64_encode($content);
    }
}
