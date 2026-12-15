<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy\Moodle;

use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Builder\MoodleImport;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

use const JSON_THROW_ON_ERROR;

/**
 * The document sidecar of a Moodle backup carries, per file, a source path that the importer
 * copies into the course documents area. A crafted backup must not be able to point that source
 * outside the extraction directory: doing so would let the importer read an arbitrary server file
 * and hand it back as a course document. This pins the path confinement that prevents it, while
 * confirming a legitimate in-archive asset is still materialized.
 */
final class MoodleImportAssetPathTraversalTest extends TestCase
{
    private string $base = '';

    protected function tearDown(): void
    {
        if ('' !== $this->base && is_dir($this->base)) {
            $this->removeTree($this->base);
        }
        parent::tearDown();
    }

    public function testTraversingAssetRelPathDoesNotLeakFileOutsideWorkDir(): void
    {
        $this->base = sys_get_temp_dir().'/ghsa_moodle_'.bin2hex(random_bytes(6));
        $workDir = $this->base.'/work';
        mkdir($workDir.'/chamilo/document', 0775, true);
        mkdir($workDir.'/assets', 0775, true);

        // A secret file placed OUTSIDE the extraction directory (sibling of workDir).
        $secretPath = $this->base.'/secret.txt';
        file_put_contents($secretPath, 'TOP-SECRET-CANARY');

        // A legitimate asset INSIDE the extraction directory.
        file_put_contents($workDir.'/assets/ok.txt', 'legit-content');

        $index = [
            'documents' => [
                [
                    'path' => 'leak.txt',
                    'title' => 'leak.txt',
                    'file_type' => 'file',
                    // Traverses out of workDir to the secret file one level above it.
                    'asset_relpath' => '../secret.txt',
                ],
                [
                    'path' => 'ok.txt',
                    'title' => 'ok.txt',
                    'file_type' => 'file',
                    'asset_relpath' => 'assets/ok.txt',
                ],
            ],
        ];
        file_put_contents(
            $workDir.'/chamilo/document/index.json',
            json_encode($index, JSON_THROW_ON_ERROR)
        );

        $import = new MoodleImport(false);
        $ref = new ReflectionClass($import);
        $method = $ref->getMethod('tryImportDocumentMeta');
        $method->setAccessible(true);

        $resources = [];
        $method->invokeArgs($import, [$workDir, &$resources]);

        // The traversed secret must never be materialized as a course document.
        self::assertFileDoesNotExist(
            $workDir.'/document/leak.txt',
            'A traversing asset_relpath must not copy a file from outside the extraction directory.'
        );

        // The legitimate in-archive asset must still import normally.
        self::assertFileExists($workDir.'/document/ok.txt');
        self::assertSame('legit-content', file_get_contents($workDir.'/document/ok.txt'));
    }

    private function removeTree(string $dir): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }
}
