<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

use const PHP_URL_PATH;
use const PHP_URL_PORT;
use const PHP_URL_QUERY;
use const STREAM_CLIENT_CONNECT;

/**
 * Minimal RFC 6455 client: one connection, text messages, no extensions.
 *
 * It exists because the OpenAI Realtime API is only reachable through a WebSocket and
 * the project has no WebSocket library. TLS certificates are always verified. Every wait
 * is bounded by an overall deadline, and every inbound message by a byte limit.
 */
#[Exclude]
final class WebSocketConnection
{
    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const int MAX_HANDSHAKE_BYTES = 16384;
    private const int IDLE_TIMEOUT = 30;

    /**
     * @var resource
     */
    private $stream;

    private bool $closed = false;

    /**
     * @param resource $stream
     */
    private function __construct(
        $stream,
        private readonly float $deadline
    ) {
        $this->stream = $stream;
    }

    /**
     * @param array<string, string> $headers extra handshake headers (for example Authorization)
     */
    public static function connect(string $url, array $headers, float $totalTimeout): self
    {
        $parts = parse_url($url);
        $scheme = \is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $host = \is_array($parts) ? ($parts['host'] ?? '') : '';
        if (!\in_array($scheme, ['ws', 'wss'], true) || '' === $host) {
            throw new RuntimeException('Invalid WebSocket URL.');
        }
        $tls = 'wss' === $scheme;
        $port = (int) (parse_url($url, PHP_URL_PORT) ?? ($tls ? 443 : 80));
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $path = '' === $path ? '/' : $path;
        $query = parse_url($url, PHP_URL_QUERY);
        if (\is_string($query) && '' !== $query) {
            $path .= '?'.$query;
        }

        $deadline = microtime(true) + $totalTimeout;
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $stream = @stream_socket_client(
            ($tls ? 'ssl://' : 'tcp://').$host.':'.$port,
            $errno,
            $error,
            min(10.0, $totalTimeout),
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (false === $stream) {
            throw new RuntimeException('Could not connect to the WebSocket server.');
        }

        $connection = new self($stream, $deadline);

        try {
            $connection->handshake($host, $path, $headers);
        } catch (RuntimeException $e) {
            $connection->close();

            throw $e;
        }

        return $connection;
    }

    public function sendText(string $payload): void
    {
        $this->writeFrame(0x1, $payload);
    }

    /**
     * Returns the next complete text/binary message, or null once the server closed the connection.
     */
    public function receive(int $maxBytes): ?string
    {
        $message = '';
        $started = false;
        while (true) {
            $head = $this->readBytes(2);
            $first = \ord($head[0]);
            $second = \ord($head[1]);
            $fin = 0 !== ($first & 0x80);
            $opcode = $first & 0x0F;
            $length = $second & 0x7F;
            if (126 === $length) {
                $length = unpack('n', $this->readBytes(2))[1];
            } elseif (127 === $length) {
                $length = unpack('J', $this->readBytes(8))[1];
            }
            if ($length < 0 || $length > $maxBytes) {
                throw new RuntimeException('The WebSocket message exceeds the allowed size.');
            }
            $mask = 0 !== ($second & 0x80) ? $this->readBytes(4) : null;
            $payload = $length > 0 ? $this->readBytes($length) : '';
            if (null !== $mask) {
                $payload ^= str_repeat($mask, (int) ceil($length / 4));
                $payload = substr($payload, 0, $length);
            }

            if (0x8 === $opcode) {
                return null;
            }
            if (0x9 === $opcode) {
                $this->writeFrame(0xA, $payload);

                continue;
            }
            if (0xA === $opcode) {
                continue;
            }
            if (0x0 === $opcode ? !$started : $started) {
                throw new RuntimeException('Unexpected WebSocket frame sequence.');
            }
            $started = true;
            $message .= $payload;
            if (\strlen($message) > $maxBytes) {
                throw new RuntimeException('The WebSocket message exceeds the allowed size.');
            }
            if ($fin) {
                return $message;
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        try {
            $this->writeFrame(0x8, pack('n', 1000));
        } catch (RuntimeException) {
            // Best effort: the peer may already be gone.
        }
        $stream = $this->stream;
        fclose($stream);
    }

    /**
     * @param array<string, string> $headers
     */
    private function handshake(string $host, string $path, array $headers): void
    {
        $key = base64_encode(random_bytes(16));
        $request = 'GET '.$path." HTTP/1.1\r\nHost: ".$host."\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            .'Sec-WebSocket-Key: '.$key."\r\nSec-WebSocket-Version: 13\r\n";
        foreach ($headers as $name => $value) {
            if (1 === preg_match('/[\r\n:]/', $name) || 1 === preg_match('/[\r\n]/', $value)) {
                throw new RuntimeException('Invalid WebSocket header.');
            }
            $request .= $name.': '.$value."\r\n";
        }
        $this->writeAll($request."\r\n");

        $response = '';
        while (!str_contains($response, "\r\n\r\n")) {
            if (\strlen($response) > self::MAX_HANDSHAKE_BYTES) {
                throw new RuntimeException('The WebSocket handshake response is too large.');
            }
            $response .= $this->readBytes(1);
        }

        $lines = explode("\r\n", $response);
        if (1 !== preg_match('#^HTTP/1\.[01] 101\b#', $lines[0])) {
            // Only the status line is reported: the body of an error page is never echoed.
            throw new RuntimeException('The WebSocket handshake was rejected ('.substr($lines[0], 0, 40).').');
        }
        $accept = null;
        foreach ($lines as $line) {
            if (0 === stripos($line, 'Sec-WebSocket-Accept:')) {
                $accept = trim(substr($line, 21));
            }
        }
        if ($accept !== base64_encode(sha1($key.self::GUID, true))) {
            throw new RuntimeException('The WebSocket handshake could not be verified.');
        }
    }

    private function writeFrame(int $opcode, string $payload): void
    {
        $length = \strlen($payload);
        $frame = \chr(0x80 | $opcode);
        if ($length < 126) {
            $frame .= \chr(0x80 | $length);
        } elseif ($length < 65536) {
            $frame .= \chr(0x80 | 126).pack('n', $length);
        } else {
            $frame .= \chr(0x80 | 127).pack('J', $length);
        }
        $mask = random_bytes(4);
        $masked = $length > 0 ? substr($payload ^ str_repeat($mask, (int) ceil($length / 4)), 0, $length) : '';
        $this->writeAll($frame.$mask.$masked);
    }

    private function writeAll(string $data): void
    {
        $offset = 0;
        $total = \strlen($data);
        while ($offset < $total) {
            $this->assertTime();
            $written = @fwrite($this->stream, substr($data, $offset));
            if (false === $written || 0 === $written) {
                throw new RuntimeException('The WebSocket connection was interrupted.');
            }
            $offset += $written;
        }
    }

    private function readBytes(int $count): string
    {
        $buffer = '';
        while (\strlen($buffer) < $count) {
            $this->assertTime();
            stream_set_timeout($this->stream, (int) max(1, min(self::IDLE_TIMEOUT, ceil($this->deadline - microtime(true)))));
            $chunk = fread($this->stream, $count - \strlen($buffer));
            if (false === $chunk || (feof($this->stream) && '' === $chunk)) {
                throw new RuntimeException('The WebSocket connection was closed unexpectedly.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function assertTime(): void
    {
        if (microtime(true) > $this->deadline) {
            throw new RuntimeException('The WebSocket operation timed out.');
        }
    }
}
