<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Security\Upload\UploadFilenamePolicy;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;
use ZipArchive;

final readonly class AssignmentBatchUpload
{
    public const int MAX_FILES = 10;

    public function __construct(
        private AssignmentFileUploadValidator $validator,
        private UploadFilenamePolicy $filenamePolicy,
    ) {}

    /**
     * Package a batch as one submission resource, preserving the existing single-file
     * download, grading, and backup contracts. Each original HTTP upload is also
     * checked by the global upload-policy and antivirus subscribers.
     */
    public function create(mixed $files, int $expectedCount, ?string $extensions): UploadedFile
    {
        if (!\is_array($files) || !array_is_list($files) || $expectedCount !== \count($files)
            || $expectedCount < 2 || $expectedCount > self::MAX_FILES
        ) {
            throw new UnprocessableEntityHttpException('Select between 2 and 10 files for one submission.');
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                throw new UnprocessableEntityHttpException('The file upload failed.');
            }
            $this->validator->validate($file, $extensions);
        }

        $name = 'submission-'.bin2hex(random_bytes(8)).'.zip';
        $policy = $this->filenamePolicy->filter($name);
        if (!$policy['allowed'] || $name !== $policy['filename']) {
            throw new UnprocessableEntityHttpException('ZIP uploads are not allowed by the campus upload policy.');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new UnprocessableEntityHttpException('ZIP uploads are unavailable on this server.');
        }
        $path = tempnam(sys_get_temp_dir(), 'assignment_batch_');
        if (false === $path) {
            throw new UnprocessableEntityHttpException('The submission archive could not be created.');
        }
        $zip = new ZipArchive();
        $opened = false;

        try {
            if (true !== $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
                throw new UnprocessableEntityHttpException('The submission archive could not be created.');
            }
            $opened = true;
            foreach ($files as $index => $file) {
                // Never allow paths, collisions or platform-reserved names in archive entries.
                $original = $file->getClientOriginalName();
                $safe = preg_replace('/[\x00-\x1f\x7f\\\\\/:*?"<>|]/u', '_', $original) ?? 'file';
                $safe = trim($safe, " .\t");
                $safe = '' !== $safe ? $safe : 'file';
                $entry = ($index + 1).'_'.$safe;
                if (!$zip->addFile($file->getPathname(), $entry) || !$zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                    throw new UnprocessableEntityHttpException('The submission archive could not be created.');
                }
            }
            $closed = $zip->close();
            $opened = false;
            if (!$closed) {
                throw new UnprocessableEntityHttpException('The submission archive could not be created.');
            }
            // API Platform persists the returned resource after controller validation.
            // Remove the temporary archive even when validation or persistence fails.
            register_shutdown_function(static function () use ($path): void {
                if (is_file($path)) {
                    @unlink($path);
                }
            });

            return new UploadedFile($path, $name, 'application/zip', null, true);
        } catch (Throwable $exception) {
            if ($opened) {
                $zip->close();
            }
            @unlink($path);

            throw $exception;
        }
    }
}
