<?php

declare(strict_types=1);

/*
 * Offline stand-in for the OpenAI Realtime WebSocket API, used by OpenAiRealtimeSpeechTest.
 * Usage: php realtime_mock_server.php <scenario> <log-file>
 * Prints the listening port on the first stdout line, serves one connection, then exits.
 */

$scenario = $argv[1] ?? 'ok';
$logFile = $argv[2] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
fwrite(\STDOUT, explode(':', (string) stream_socket_get_name($server, false))[1]."\n");
$conn = stream_socket_accept($server, 20);

$headers = '';
while (!str_contains($headers, "\r\n\r\n")) {
    $headers .= fread($conn, 1);
}
preg_match('/Sec-WebSocket-Key: (\S+)/i', $headers, $m);
$accept = 'badaccept' === $scenario ? 'AAAA' : base64_encode(sha1($m[1].'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
fwrite($conn, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ".$accept."\r\n\r\n");

function frame(int $opcode, string $payload, bool $fin = true): string
{
    $len = strlen($payload);
    $h = chr(($fin ? 0x80 : 0) | $opcode);
    if ($len < 126) {
        return $h.chr($len).$payload;
    }
    if ($len < 65536) {
        return $h.chr(126).pack('n', $len).$payload;
    }

    return $h.chr(127).pack('J', $len).$payload;
}

function readClientFrame($conn): ?string
{
    $h = fread($conn, 2);
    if (!is_string($h) || 2 !== strlen($h)) {
        return null;
    }
    $len = ord($h[1]) & 0x7F;
    if (126 === $len) {
        $len = unpack('n', fread($conn, 2))[1];
    } elseif (127 === $len) {
        $len = unpack('J', fread($conn, 8))[1];
    }
    $mask = fread($conn, 4);
    $data = '';
    while (strlen($data) < $len) {
        $data .= fread($conn, $len - strlen($data));
    }

    return substr($data ^ str_repeat($mask, (int) ceil($len / 4)), 0, $len);
}

fwrite($conn, frame(1, '{"type":"session.created"}'));
$received = [];
while (count($received) < 3) {
    $payload = readClientFrame($conn);
    if (null === $payload) {
        break;
    }
    $received[] = json_decode($payload, true);
}
file_put_contents($logFile, json_encode(['request' => $headers, 'events' => $received]));

if ('error' === $scenario) {
    fwrite($conn, frame(1, '{"type":"error","error":{"code":"invalid_model","message":"secret detail"}}'));
} elseif ('failed' === $scenario) {
    fwrite($conn, frame(1, '{"type":"response.done","response":{"status":"failed"}}'));
} elseif ('closed' === $scenario) {
    fwrite($conn, frame(8, pack('n', 1000)));
} elseif ('oversize' === $scenario) {
    fwrite($conn, frame(1, json_encode(['type' => 'response.output_audio.delta', 'delta' => base64_encode(str_repeat('a', 5000))])));
    fwrite($conn, frame(1, '{"type":"response.done","response":{"status":"completed"}}'));
} elseif ('ok' === $scenario) {
    $d = static fn (string $pcm): string => json_encode(['type' => 'response.output_audio.delta', 'delta' => base64_encode($pcm)]);
    fwrite($conn, frame(9, 'ping'));
    fwrite($conn, frame(1, $d('AAAA')));
    $second = $d('BBBB');
    fwrite($conn, frame(1, substr($second, 0, 20), false));
    fwrite($conn, frame(0, substr($second, 20)));
    fwrite($conn, frame(1, $d(str_repeat('C', 60000))));
    fwrite($conn, frame(1, '{"type":"response.done","response":{"status":"completed"}}'));
}
usleep(200000);
fclose($conn);
