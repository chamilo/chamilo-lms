<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Mcp;

use Chamilo\CoreBundle\AiProvider\AiImageProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Ai\AiRequestQuotaGuard;
use InvalidArgumentException;
use Mcp\Server\ClientGateway;
use RuntimeException;

/**
 * Asks the configured AI image provider for one image on behalf of a teacher, once the course AI feature is
 * enabled and the user quota allows it. Shared by every MCP tool that generates an image, so the quota and
 * validation rules live in one place. It stores nothing: the caller decides where the image goes.
 */
readonly class McpAiImageGenerator
{
    private const int MAX_PROMPT_LENGTH = 4_000;

    public function __construct(
        private McpCourseAiFeatureManager $courseAiFeatureManager,
        private AiProviderFactory $aiProviderFactory,
        private AiRequestQuotaGuard $quotaGuard,
    ) {}

    /**
     * @return array{
     *     result: array<string, mixed>|string,
     *     features_enabled: list<string>,
     *     topic: string,
     *     prompt: string,
     *     language: string,
     *     provider: string
     * }
     */
    public function generate(
        Course $course,
        User $user,
        string $operation,
        string $topic,
        ?string $prompt,
        ?string $language,
        ?string $provider,
        ?ClientGateway $client = null,
    ): array {
        $featuresEnabled = $this->courseAiFeatureManager->ensureEnabled(
            $course,
            $user,
            'image_generator',
            $operation,
        );

        $topic = trim(strip_tags($topic));
        if ('' === $topic) {
            throw new InvalidArgumentException('The illustration topic is required.');
        }

        if (mb_strlen($topic) > 1_000) {
            throw new InvalidArgumentException('The illustration topic cannot be longer than 1000 characters.');
        }

        $prompt = null !== $prompt ? trim($prompt) : '';
        if ('' === $prompt) {
            $prompt = $topic;
        }

        if (mb_strlen($prompt) > self::MAX_PROMPT_LENGTH) {
            throw new InvalidArgumentException('The image prompt cannot be longer than 4000 characters.');
        }

        $language = null !== $language ? trim($language) : '';
        if ('' === $language) {
            $language = $course->getCourseLanguage();
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,20}$/', $language)) {
            throw new InvalidArgumentException('The image language code is invalid.');
        }

        $availableProviders = $this->aiProviderFactory->getProvidersForType('image');
        if ([] === $availableProviders) {
            throw new RuntimeException('No AI providers are configured for image generation.');
        }

        $provider = null !== $provider ? trim($provider) : '';
        if ('' === $provider) {
            $provider = (string) $availableProviders[0];
        }

        if (!\in_array($provider, $availableProviders, true)) {
            throw new InvalidArgumentException('The selected AI image provider is not available.');
        }

        $this->quotaGuard->assertCanRequest($user, $provider, 'image');

        $imageProvider = $this->aiProviderFactory->getProvider($provider, 'image');
        if (!$imageProvider instanceof AiImageProviderInterface) {
            throw new RuntimeException('The selected provider does not support image generation.');
        }

        $client?->progress(0.0, 1.0, 'Generating the illustration with the AI provider...');

        $result = $imageProvider->generateImage(
            $prompt,
            'document_image_generate',
            [
                'language' => $language,
                'n' => 1,
                'cid' => (int) $course->getId(),
            ],
        );

        if (null === $result || [] === $result) {
            throw new RuntimeException('The AI provider returned an empty image.');
        }

        if (\is_string($result) && str_starts_with(strtolower(trim($result)), 'error:')) {
            throw new RuntimeException(trim(substr($result, 6)));
        }

        return [
            'result' => $result,
            'features_enabled' => $featuresEnabled,
            'topic' => $topic,
            'prompt' => $prompt,
            'language' => $language,
            'provider' => $provider,
        ];
    }
}
