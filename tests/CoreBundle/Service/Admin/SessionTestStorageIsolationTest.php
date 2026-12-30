<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Repository\AssetRepository;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SessionTestStorageIsolationTest extends KernelTestCase
{
    public function testUploadedFilesUseDedicatedTestStorage(): void
    {
        $kernel = self::bootKernel();
        self::assertSame('test', $kernel->getEnvironment());
        $container = self::getContainer();
        $assetFilesystem = $container->get(AssetRepository::class)->getFileSystem();
        $resourceFilesystem = $container->get('oneup_flysystem.resource_filesystem');
        self::assertInstanceOf(FilesystemOperator::class, $resourceFilesystem);
        $root = $kernel->getProjectDir();
        foreach (['assets' => $assetFilesystem, 'resource' => $resourceFilesystem] as $folder => $filesystem) {
            $name = 'qa-storage-isolation-'.bin2hex(random_bytes(16)).'.txt';
            $testPath = $root.'/var/test-results/phpunit/'.$folder.'/'.$name;
            $devPath = $root.'/var/upload/'.$folder.'/'.$name;
            self::assertFileDoesNotExist($testPath);
            self::assertFileDoesNotExist($devPath);
            self::assertFalse($filesystem->fileExists($name));

            try {
                $filesystem->write($name, $name);
                self::assertFileExists($testPath);
                self::assertSame($name, file_get_contents($testPath));
                self::assertFileDoesNotExist($devPath);
            } finally {
                if ($filesystem->fileExists($name)) {
                    $filesystem->delete($name);
                }
            }
        }
    }
}
