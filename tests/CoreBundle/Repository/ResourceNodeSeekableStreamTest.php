<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use PHPUnit\Framework\TestCase;

use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * ZipStream reads each file twice, so it needs to go back to the start. The streams of remote storages (S3, Google
 * Cloud) come straight from an HTTP response and cannot: the ZIP downloads failed, or left files out.
 */
final class ResourceNodeSeekableStreamTest extends TestCase
{
    private const CONTENT = 'content of the file';

    public function testStreamOfARemoteStorageCanBeReadTwice(): void
    {
        [$remote, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($writer, self::CONTENT);
        fclose($writer);
        self::assertFalse(stream_get_meta_data($remote)['seekable']);

        $stream = $this->seekableStream($remote);

        self::assertSame(self::CONTENT, stream_get_contents($stream));
        self::assertTrue(rewind($stream));
        self::assertSame(self::CONTENT, stream_get_contents($stream));
    }

    public function testStreamOfALocalFileIsNotCopied(): void
    {
        $local = fopen('php://temp', 'w+');

        self::assertSame($local, $this->seekableStream($local));
    }

    /**
     * @param resource $stored
     *
     * @return resource|null
     */
    private function seekableStream($stored)
    {
        $repository = $this->getMockBuilder(ResourceNodeRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getResourceNodeFileStream'])
            ->getMock()
        ;
        $repository->expects(self::once())->method('getResourceNodeFileStream')->willReturn($stored);

        return $repository->getResourceNodeFileSeekableStream(new ResourceNode(), new ResourceFile());
    }
}
