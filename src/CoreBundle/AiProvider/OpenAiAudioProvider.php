<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use RuntimeException;

/** OpenAI Speech API adapter. Model and voice are selected by the administrator. */
final class OpenAiAudioProvider extends AbstractAudioProvider
{
    protected function providerName(): string
    {
        return 'openai';
    }

    protected function requestSpeech(string $text): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => 'audio/mpeg',
        ];
        foreach (['organization_id' => 'OpenAI-Organization', 'project_id' => 'OpenAI-Project'] as $key => $header) {
            if ('' !== trim((string) ($this->config[$key] ?? ''))) {
                $headers[$header] = (string) $this->config[$key];
            }
        }

        $response = $this->httpClient->request('POST', 'https://api.openai.com/v1/audio/speech', $this->requestOptions(self::MAX_AUDIO_BYTES) + [
            'headers' => $headers,
            'json' => [
                'model' => $this->model,
                'voice' => $this->voice,
                'input' => $text,
                'response_format' => 'mp3',
            ],
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new RuntimeException('OpenAI speech generation failed.');
        }

        return [
            'binary' => $response->getContent(false),
            'mimeType' => 'audio/mpeg',
            'extension' => 'mp3',
        ];
    }
}
