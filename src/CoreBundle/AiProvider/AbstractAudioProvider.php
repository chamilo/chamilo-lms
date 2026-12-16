<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use finfo;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use const FILEINFO_MIME_TYPE;

/** Shared request limits and usage accounting for configured speech providers. */
abstract class AbstractAudioProvider implements AiAudioProviderInterface
{
    public const int MAX_CHARACTERS = 4096;
    public const int MAX_AUDIO_BYTES = 16_777_216;

    protected string $apiKey;
    protected string $model;
    protected string $voice;

    /**
     * @var array<string, mixed>
     */
    protected array $config;
    private int $tokenCost;

    public function __construct(
        protected readonly HttpClientInterface $httpClient,
        SettingsManager $settingsManager,
        private readonly AiRequestsRepository $aiRequestsRepository,
        private readonly Security $security,
    ) {
        $raw = $settingsManager->getSetting('ai_helpers.ai_providers', true);
        $providers = \is_string($raw) ? json_decode($raw, true) : $raw;
        $config = \is_array($providers) ? ($providers[$this->providerName()] ?? null) : null;
        $audio = \is_array($config) ? ($config['audio'] ?? null) : null;
        if (!\is_array($audio)) {
            throw new RuntimeException('Audio generation is not configured.');
        }

        $this->config = $config;
        $this->apiKey = trim((string) ($config['api_key'] ?? ''));
        $this->model = $this->resolveModel($audio);
        $this->voice = trim((string) ($audio['voice'] ?? ''));
        $this->tokenCost = max(0, (int) ($audio['token_cost'] ?? 0));
        if ('' === $this->apiKey || '' === $this->model || '' === $this->voice || 0 === $this->tokenCost) {
            throw new RuntimeException('Audio generation requires an API key, model, voice and positive token_cost.');
        }
    }

    final public function synthesizeSpeech(string $text): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || (int) $user->getId() <= 0) {
            throw new RuntimeException('An authenticated Chamilo user is required.');
        }
        $text = trim($text);
        if ('' === $text || mb_strlen($text) > self::MAX_CHARACTERS) {
            throw new RuntimeException('The narration text is empty or exceeds the supported length.');
        }

        $audio = $this->requestSpeech($text);

        // The provider may not report usage for binary responses. Use the configured
        // reservation, matching AiRequestQuotaGuard, rather than recording zero usage.
        $request = new AiRequests();
        $request
            ->setUserId((int) $user->getId())
            ->setToolName('learnpath_audio')
            ->setRequestText(\sprintf('Learning path narration (%d characters)', mb_strlen($text)))
            ->setAiProvider($this->providerName())
            ->setAiModel($this->model)
            ->setPromptTokens(0)
            ->setCompletionTokens(0)
            ->setTotalTokens($this->tokenCost)
        ;
        $this->aiRequestsRepository->save($request);

        $bytes = $audio['binary'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $expected = match ($audio['extension']) {
            'mp3' => ['audio/mpeg', 'audio/mp3'],
            'wav' => ['audio/x-wav', 'audio/wav', 'audio/vnd.wave'],
            default => [],
        };
        if ('' === $bytes || \strlen($bytes) > self::MAX_AUDIO_BYTES || !\in_array($mime, $expected, true)) {
            throw new RuntimeException('The audio provider returned an unsupported or invalid file.');
        }

        return $audio;
    }

    /**
     * @param array<string, mixed> $audio
     */
    protected function resolveModel(array $audio): string
    {
        return trim((string) ($audio['model'] ?? ''));
    }

    abstract protected function providerName(): string;

    /**
     * @return array{binary: string, mimeType: string, extension: string}
     */
    abstract protected function requestSpeech(string $text): array;

    /**
     * @return array<string, mixed>
     */
    protected function requestOptions(int $maxBytes): array
    {
        return [
            'timeout' => 45,
            'max_duration' => 60,
            'max_redirects' => 0,
            'on_progress' => static function (int $downloaded, int $size) use ($maxBytes): void {
                if ($downloaded > $maxBytes || $size > $maxBytes) {
                    throw new RuntimeException('The generated audio exceeds the maximum allowed size.');
                }
            },
        ];
    }
}
