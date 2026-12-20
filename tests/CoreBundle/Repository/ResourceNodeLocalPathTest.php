<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\TestCase;

use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * Exports need files on the disk. Local files must be used as they are, and remote ones copied, without leaving these
 * copies on the server.
 */
final class ResourceNodeLocalPathTest extends TestCase
{
    public function testALocalFileIsNotCopied(): void
    {
        $repository = $this->repository(static fn () => fopen(__FILE__, 'r'));

        self::assertSame(__FILE__, $repository->getLocalPath(new ResourceFile()));
        $repository->reset();
        self::assertFileExists(__FILE__);
    }

    public function testARemoteFileIsCopiedOnceAndDeletedAtTheEnd(): void
    {
        $reads = 0;
        $repository = $this->repository(static function () use (&$reads) {
            $reads++;
            [$remote, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            fwrite($writer, 'content');
            fclose($writer);

            return $remote;
        });

        $path = $repository->getLocalPath(new ResourceFile());

        self::assertSame('content', file_get_contents((string) $path));
        self::assertSame('file.txt', basename((string) $path), 'The extension is used to find the type of the file.');
        self::assertSame($path, $repository->getLocalPath(new ResourceFile()));
        self::assertSame(1, $reads);

        $repository->reset();
        self::assertDirectoryDoesNotExist(\dirname((string) $path, 2));
    }

    public function testAFileThatCannotBeReadIsRemembered(): void
    {
        $repository = $this->repository(static fn () => throw new UnableToReadFile('no file'));
        $file = (new ResourceFile())->setOriginalName('report.pdf');

        self::assertNull($repository->getLocalPath($file));
        self::assertSame(['report.pdf'], $repository->getUnreadableFiles());
        $repository->reset();
        self::assertSame([], $repository->getUnreadableFiles());
    }

    private function repository(callable $readStream): ResourceNodeRepository
    {
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('readStream')->willReturnCallback($readStream);
        $repository = $this->getMockBuilder(ResourceNodeRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getFilename', 'getFileSystem'])
            ->getMock()
        ;
        $repository->method('getFilename')->willReturn('/a/b/file.txt');
        $repository->method('getFileSystem')->willReturn($storage);

        return $repository;
    }
}
