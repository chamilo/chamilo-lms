<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OpenAI speech adapter. Model and voice are selected by the administrator.
 *
 * gpt-realtime-* models are served over the Realtime WebSocket API. Any other model
 * (tts-1, gpt-4o-mini-tts, ...) keeps using the legacy Speech endpoint, so platforms
 * configured before the change keep working until OpenAI shuts that endpoint down.
 */
final class OpenAiAudioProvider extends AbstractAudioProvider
{
    private const string SPEECH_ENDPOINT = 'https://api.openai.com/v1/audio/speech';

    public function __construct(
        HttpClientInterface $httpClient,
        SettingsManager $settingsManager,
        AiRequestsRepository $aiRequestsRepository,
        Security $security,
        private readonly OpenAiRealtimeSpeech $realtime = new OpenAiRealtimeSpeech(),
    ) {
        parent::__construct($httpClient, $settingsManager, $aiRequestsRepository, $security);
    }

    protected function providerName(): string
    {
        return 'openai';
    }

    protected function resolveModel(array $audio): string
    {
        // Keep credentials restricted to the official service, even if a URL is configured.
        $url = $audio['url'] ?? null;
        if (null !== $url && !\in_array($url, [OpenAiRealtimeSpeech::ENDPOINT, self::SPEECH_ENDPOINT], true)) {
            throw new RuntimeException('Invalid OpenAI speech endpoint.');
        }

        return parent::resolveModel($audio);
    }

    protected function requestSpeech(string $text): array
    {
        $headers = [];
        foreach (['organization_id' => 'OpenAI-Organization', 'project_id' => 'OpenAI-Project'] as $key => $header) {
            if ('' !== trim((string) ($this->config[$key] ?? ''))) {
                $headers[$header] = (string) $this->config[$key];
            }
        }

        if (str_starts_with($this->model, 'gpt-realtime')) {
            $pcm = $this->realtime->synthesize(
                $this->apiKey,
                $this->model,
                $this->voice,
                $text,
                self::MAX_AUDIO_BYTES - 44,
                $headers
            );

            return [
                'binary' => OpenAiRealtimeSpeech::pcmToWav($pcm),
                'mimeType' => 'audio/wav',
                'extension' => 'wav',
            ];
        }

        $response = $this->httpClient->request('POST', self::SPEECH_ENDPOINT, $this->requestOptions(self::MAX_AUDIO_BYTES) + [
            'headers' => ['Authorization' => 'Bearer '.$this->apiKey, 'Accept' => 'audio/mpeg'] + $headers,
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
