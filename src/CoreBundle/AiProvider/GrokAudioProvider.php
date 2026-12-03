<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use RuntimeException;

/** xAI Text-to-Speech REST adapter; returns MP3 bytes without requesting timestamps. */
final class GrokAudioProvider extends AbstractAudioProvider
{
    private const string ENDPOINT = 'https://api.x.ai/v1/tts';

    protected function providerName(): string
    {
        return 'grok';
    }

    protected function resolveModel(array $audio): string
    {
        // Keep credentials restricted to the official service, even if a URL is configured.
        if (self::ENDPOINT !== ($audio['url'] ?? self::ENDPOINT)) {
            throw new RuntimeException('Invalid Grok speech endpoint.');
        }
        $language = $audio['language'] ?? 'auto';
        if (!\is_string($language) || 1 !== preg_match('/^(?:auto|[a-z]{2,3}(?:-[a-z0-9]{2,8})*)$/iD', $language)) {
            throw new RuntimeException('Invalid Grok speech language.');
        }

        // This identifier is used for local usage accounting only; xAI does not take a model field.
        return 'grok-tts';
    }

    protected function requestSpeech(string $text): array
    {
        $response = $this->httpClient->request('POST', self::ENDPOINT, $this->requestOptions(self::MAX_AUDIO_BYTES) + [
            'headers' => [
                'Authorization' => 'Bearer '.$this->apiKey,
                'Accept' => 'audio/mpeg',
            ],
            'json' => [
                'text' => $text,
                'voice_id' => $this->voice,
                'language' => $this->config['audio']['language'] ?? 'auto',
                'output_format' => ['codec' => 'mp3'],
                'with_timestamps' => false,
            ],
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new RuntimeException('Grok speech generation failed.');
        }

        return [
            'binary' => $response->getContent(false),
            'mimeType' => 'audio/mpeg',
            'extension' => 'mp3',
        ];
    }
}
