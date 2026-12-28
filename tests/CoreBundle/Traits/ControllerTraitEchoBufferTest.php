<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Traits;

use Chamilo\CourseBundle\Controller\ToolBaseController;
use PHPUnit\Framework\TestCase;

use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * A range request (seeking in a video) must return the requested bytes. The streams of remote storages (S3, Google
 * Cloud) come straight from an HTTP response and cannot seek.
 */
final class ControllerTraitEchoBufferTest extends TestCase
{
    public function testSendsTheRequestedRangeOfASeekableStream(): void
    {
        $content = $this->content();
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $content);

        self::assertSame(substr($content, 10000, 500), $this->echoBuffer($stream, 10000, 500));
    }

    public function testSendsTheRequestedRangeOfAStreamThatCannotSeek(): void
    {
        $content = $this->content();

        self::assertSame(substr($content, 10000, 500), $this->echoBuffer($this->unseekableStream($content), 10000, 500));
    }

    public function testSendsAWholeStreamThatCannotSeek(): void
    {
        $content = $this->content();

        self::assertSame($content, $this->echoBuffer($this->unseekableStream($content), 0, \strlen($content)));
    }

    /**
     * 20,000 bytes, where each block of 5 bytes is its own position.
     */
    private function content(): string
    {
        return implode('', array_map(static fn (int $i): string => \sprintf('%05d', $i * 5), range(0, 3999)));
    }

    /**
     * @return resource
     */
    private function unseekableStream(string $content)
    {
        [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($writer, $content);
        fclose($writer);
        self::assertFalse(stream_get_meta_data($reader)['seekable']);

        return $reader;
    }

    /**
     * @param resource $stream
     */
    private function echoBuffer($stream, int $start, int $length): string
    {
        $controller = new class extends ToolBaseController {
            /**
             * @param resource $stream
             */
            public function send($stream, int $start, int $length): void
            {
                $this->echoBuffer($stream, $start, $length);
            }
        };

        ob_start();
        $controller->send($stream, $start, $length);

        return (string) ob_get_clean();
    }
}
