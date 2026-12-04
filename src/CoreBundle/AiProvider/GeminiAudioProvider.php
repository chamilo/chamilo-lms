<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use RuntimeException;

use const JSON_THROW_ON_ERROR;

/** Gemini text-to-speech via the Interactions API (single speaker, WAV output). */
final class GeminiAudioProvider extends AbstractAudioProvider
{
    protected function providerName(): string
    {
        return 'gemini';
    }

    protected function requestSpeech(string $text): array
    {
        // Base64 needs additional response space compared to the binary file.
        $maxResponseBytes = 24 * 1024 * 1024;
        $response = $this->httpClient->request('POST', 'https://generativelanguage.googleapis.com/v1beta/interactions', $this->requestOptions($maxResponseBytes) + [
            'headers' => ['x-goog-api-key' => $this->apiKey],
            'json' => [
                'model' => $this->model,
                'input' => [[
                    'type' => 'user_input',
                    'content' => [['type' => 'text', 'text' => $text]],
                ]],
                'response_format' => ['type' => 'audio'],
                'generation_config' => ['speech_config' => [['voice' => $this->voice]]],
            ],
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new RuntimeException('Gemini speech generation failed.');
        }

        $raw = $response->getContent(false);
        if (\strlen($raw) > $maxResponseBytes) {
            throw new RuntimeException('The generated audio exceeds the maximum allowed size.');
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $encoded = null;
        foreach ($data['steps'] ?? [] as $step) {
            if ('model_output' !== ($step['type'] ?? null)) {
                continue;
            }
            foreach ($step['content'] ?? [] as $part) {
                if ('audio' === ($part['type'] ?? null) && \is_string($part['data'] ?? null)) {
                    $encoded = $part['data'];
                }
            }
        }
        $binary = \is_string($encoded) ? base64_decode($encoded, true) : false;
        if (false === $binary || '' === $binary) {
            throw new RuntimeException('Gemini did not return audio content.');
        }

        return ['binary' => $binary, 'mimeType' => 'audio/wav', 'extension' => 'wav'];
    }
}
