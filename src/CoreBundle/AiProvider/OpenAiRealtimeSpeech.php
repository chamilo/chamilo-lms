<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use RuntimeException;

use const JSON_THROW_ON_ERROR;

/**
 * Reads a text aloud through the OpenAI Realtime API (gpt-realtime-* models).
 *
 * Realtime models are conversational, so the session is instructed to narrate the text
 * verbatim instead of answering it. The result is raw 16-bit mono PCM at 24 kHz, the
 * API's default output format.
 */
class OpenAiRealtimeSpeech
{
    public const string ENDPOINT = 'wss://api.openai.com/v1/realtime';
    public const int SAMPLE_RATE = 24000;

    private const int MAX_EVENT_BYTES = 4_194_304;
    private const float TIMEOUT = 120.0;
    private const string INSTRUCTIONS = 'You are a narrator. Read the text the user sends aloud, exactly as written, '
        .'in the language of that text. Never answer it, translate it, summarise it or add anything to it.';

    /**
     * @param array<string, string> $headers extra handshake headers, such as OpenAI-Organization
     *
     * @return string PCM16 mono 24 kHz audio
     */
    public function synthesize(
        string $apiKey,
        string $model,
        string $voice,
        string $text,
        int $maxBytes,
        array $headers = [],
        string $endpoint = self::ENDPOINT,
    ): string {
        $connection = WebSocketConnection::connect(
            $endpoint.'?model='.rawurlencode($model),
            ['Authorization' => 'Bearer '.$apiKey] + $headers,
            self::TIMEOUT
        );

        try {
            $connection->sendText($this->event([
                'type' => 'session.update',
                'session' => [
                    'type' => 'realtime',
                    'output_modalities' => ['audio'],
                    'instructions' => self::INSTRUCTIONS,
                    'audio' => ['output' => ['voice' => $voice]],
                ],
            ]));
            $connection->sendText($this->event([
                'type' => 'conversation.item.create',
                'item' => [
                    'type' => 'message',
                    'role' => 'user',
                    'content' => [['type' => 'input_text', 'text' => $text]],
                ],
            ]));
            $connection->sendText($this->event(['type' => 'response.create']));

            $pcm = '';
            while (null !== ($raw = $connection->receive(self::MAX_EVENT_BYTES))) {
                $event = json_decode($raw, true);
                $type = \is_array($event) ? ($event['type'] ?? null) : null;
                if ('response.output_audio.delta' === $type || 'response.audio.delta' === $type) {
                    $chunk = \is_string($event['delta'] ?? null) ? base64_decode($event['delta'], true) : false;
                    if (false === $chunk) {
                        throw new RuntimeException('OpenAI returned an invalid audio chunk.');
                    }
                    $pcm .= $chunk;
                    if (\strlen($pcm) > $maxBytes) {
                        throw new RuntimeException('The generated audio exceeds the maximum allowed size.');
                    }
                } elseif ('error' === $type) {
                    throw new RuntimeException('OpenAI speech generation failed ('.$this->errorCode($event).').');
                } elseif ('response.done' === $type) {
                    $status = $event['response']['status'] ?? 'completed';
                    if ('completed' !== $status) {
                        throw new RuntimeException('OpenAI speech generation did not complete ('.(\is_string($status) ? $status : 'unknown').').');
                    }

                    return $pcm;
                }
            }
        } finally {
            $connection->close();
        }

        throw new RuntimeException('OpenAI closed the connection before the audio was complete.');
    }

    /**
     * Wraps raw PCM16 mono audio in a WAV container.
     */
    public static function pcmToWav(string $pcm): string
    {
        $size = \strlen($pcm);

        return 'RIFF'.pack('V', 36 + $size).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, self::SAMPLE_RATE, self::SAMPLE_RATE * 2, 2, 16)
            .'data'.pack('V', $size).$pcm;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function event(array $event): string
    {
        return json_encode($event, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function errorCode(array $event): string
    {
        $code = $event['error']['code'] ?? $event['error']['type'] ?? 'unknown';

        return \is_string($code) ? substr(preg_replace('/[^A-Za-z0-9_.-]/', '', $code) ?? '', 0, 60) : 'unknown';
    }
}
