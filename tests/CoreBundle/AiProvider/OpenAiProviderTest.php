<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\OpenAiProvider;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenAiProviderTest extends TestCase
{
    #[DataProvider('modelProvider')]
    public function testReasoningModelsGetParametersTheyAccept(string $model, bool $reasoning): void
    {
        $provider = (new ReflectionClass(OpenAiProvider::class))->newInstanceWithoutConstructor();
        $chat = (new ReflectionMethod(OpenAiProvider::class, 'chatLimits'))->invoke($provider, $model, 0.7, 500);
        $responses = (new ReflectionMethod(OpenAiProvider::class, 'responsesLimits'))->invoke($provider, $model, 0.2, 900);

        if ($reasoning) {
            // Effort "none" keeps the whole budget for the answer instead of spending it on reasoning.
            self::assertSame(['max_completion_tokens' => 500, 'reasoning_effort' => 'none'], $chat);
            self::assertSame(['max_output_tokens' => 900, 'reasoning' => ['effort' => 'none']], $responses);

            return;
        }
        self::assertSame(['temperature' => 0.7, 'max_tokens' => 500], $chat);
        self::assertSame(['temperature' => 0.2, 'max_output_tokens' => 900], $responses);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function modelProvider(): iterable
    {
        // Verified live: gpt-6-luna rejects max_tokens and any temperature other than 1.
        yield 'gpt-6-luna' => ['gpt-6-luna', true];

        yield 'gpt-6.3-astra' => ['gpt-6.3-astra', true];

        yield 'gpt-4o-mini still takes the classic parameters' => ['gpt-4o-mini', false];

        yield 'image models are not chat models' => ['gpt-image-2.6-flare', false];
    }

    public function testVideoBlockCanNameAnotherServiceWithItsOwnKeyModelLengthAndSize(): void
    {
        $requests = [];
        $provider = $this->createVideoProvider([
            'url' => 'https://video.example.com/v1/videos',
            'api_key' => 'video-key',
            'model' => 'Wan-AI/Wan2.2-T2V-A14B-Diffusers',
            'seconds' => '5',
            'size' => '1920x1080',
        ], $requests);

        $provider->generateVideo('A cat', 'document');
        $provider->getVideoJobStatus('video_1');
        $provider->getVideoJobContentAsBase64('video_1');

        self::assertSame([
            ['POST', 'https://video.example.com/v1/videos', 'Authorization: Bearer video-key'],
            ['GET', 'https://video.example.com/v1/videos/video_1', 'Authorization: Bearer video-key'],
            ['GET', 'https://video.example.com/v1/videos/video_1/content', 'Authorization: Bearer video-key'],
        ], array_map(static fn (array $request): array => \array_slice($request, 0, 3), $requests));
        self::assertStringContainsString('Wan-AI/Wan2.2-T2V-A14B-Diffusers', $requests[0][3]);
        self::assertStringContainsString("\r\n5\r\n", $requests[0][3]);
        self::assertStringContainsString('1920x1080', $requests[0][3]);
    }

    public function testVideoRequestsUseTheProviderKeyWhenTheVideoBlockHasNone(): void
    {
        $requests = [];
        $provider = $this->createVideoProvider(['url' => 'https://video.example.com/v1/videos', 'model' => 'wan2.2-t2v'], $requests);

        $provider->generateVideo('A cat', 'document');

        self::assertSame('Authorization: Bearer openai-key', $requests[0][2]);
    }

    /**
     * @param array<string, string> $video
     */
    #[DataProvider('closedVideoServiceProvider')]
    public function testClosedOpenAiVideoServiceIsNotCalled(array $video): void
    {
        $requests = [];
        $provider = $this->createVideoProvider($video, $requests);

        $result = $provider->generateVideo('A cat', 'document');

        self::assertIsString($result);
        self::assertStringStartsWith('Error: OpenAI closed its Videos API on 2026-09-24.', $result);
        self::assertSame([], $requests);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function closedVideoServiceProvider(): iterable
    {
        yield 'former example block' => [['url' => 'https://api.openai.com/v1/videos', 'model' => 'sora-2']];

        yield 'no model' => [['seconds' => '8']];
    }

    /**
     * @param array<string, string>                       $video
     * @param list<array{string, string, string, string}> $requests method, URL, authorization header and body of each request
     */
    private function createVideoProvider(array $video, array &$requests): OpenAiProvider
    {
        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn(['openai' => ['api_key' => 'openai-key', 'video' => $video]]);

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $body = '';
            while (\is_callable($options['body'] ?? null) && '' !== $chunk = $options['body'](8192)) {
                $body .= $chunk;
            }
            $requests[] = [$method, $url, $options['normalized_headers']['authorization'][0], $body];

            return new MockResponse('{"id":"video_1","status":"queued"}');
        });

        return new OpenAiProvider($httpClient, $settings, $this->createStub(AiRequestsRepository::class), $security);
    }
}
