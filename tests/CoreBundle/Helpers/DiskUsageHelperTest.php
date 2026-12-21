<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\DiskUsageHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The disk usage shown to the administrator must include the uploads, also when var/upload is a link to another
 * volume, and must not count a file twice.
 */
final class DiskUsageHelperTest extends TestCase
{
    private const FILE_SIZE = 1024 * 1024;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/'.uniqid('disk_usage_', true);
        mkdir($this->root.'/var', 0o777, true);
        mkdir($this->root.'/volume');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testCountsFilesInSubdirectories(): void
    {
        mkdir($this->root.'/var/upload/resource', 0o777, true);
        $this->createFile('var/upload/resource/a');
        $this->createFile('var/.hidden');

        $this->assertUsedFiles(2);
    }

    public function testFollowsALinkToAnotherVolume(): void
    {
        $this->createFile('volume/a');
        symlink($this->root.'/volume', $this->root.'/var/upload');

        $this->assertUsedFiles(1);
    }

    public function testCountsAFileOnceWhateverLeadsToIt(): void
    {
        $this->createFile('var/a');
        link($this->root.'/var/a', $this->root.'/var/hard_link');
        symlink($this->root.'/var/a', $this->root.'/var/symbolic_link');

        $this->assertUsedFiles(1);
    }

    public function testSurvivesLinkLoopsAndBrokenLinks(): void
    {
        $this->createFile('var/a');
        symlink($this->root.'/var', $this->root.'/var/loop');
        symlink($this->root.'/missing', $this->root.'/var/broken');

        $this->assertUsedFiles(1);
    }

    public function testMissingDirectoryUsesNothing(): void
    {
        self::assertSame(0, (new DiskUsageHelper($this->root.'/missing'))->getUsedBytes());
    }

    private function createFile(string $path): void
    {
        file_put_contents($this->root.'/'.$path, random_bytes(self::FILE_SIZE));
    }

    /**
     * Directories use a little space too, and how much depends on the file system.
     */
    private function assertUsedFiles(int $count): void
    {
        $bytes = (new DiskUsageHelper($this->root.'/var'))->getUsedBytes();

        self::assertSame($count, (int) round($bytes / self::FILE_SIZE));
    }
}
