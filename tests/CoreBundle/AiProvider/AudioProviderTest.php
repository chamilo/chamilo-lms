<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\GeminiAudioProvider;
use Chamilo\CoreBundle\AiProvider\OpenAiAudioProvider;
use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class AudioProviderTest extends TestCase
{
    public function testAudioIsOptInAndInvalidConfigurationDoesNotEnableIt(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $repo = $this->createMock(AiRequestsRepository::class);
        $security = $this->createMock(Security::class);
        foreach ([null, [], ['model' => 'tts-1', 'voice' => 'alloy']] as $audio) {
            $config = ['openai' => ['api_key' => 'test-key', 'text' => ['model' => 'test']]];
            if (null !== $audio) {
                $config['openai']['audio'] = $audio;
            }
            $factory = new AiProviderFactory($http, $this->settings($config), $repo, $security);
            self::assertSame([], $factory->getProvidersForType('audio'));
            self::assertSame(['openai'], $factory->getProvidersForType('text'));
        }
    }

    public function testGeminiSynthesisUsesAnExplicitSpeechModelAndAccountsForQuota(): void
    {
        $pcm = str_repeat("\0\0", 2400);
        $wav = 'RIFF'.pack('V', 36 + \strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16).'data'.pack('V', \strlen($pcm)).$pcm;
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn(json_encode([
            'steps' => [['type' => 'model_output', 'content' => [['type' => 'audio', 'data' => base64_encode($wav)]]]],
        ]));
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->with('POST', 'https://generativelanguage.googleapis.com/v1beta/interactions', self::callback(static function (array $options): bool {
            return 0 === $options['max_redirects']
                && 'test-key' === $options['headers']['x-goog-api-key']
                && 'gemini-3.8-flash-tts' === $options['json']['model']
                && 'Hello learners.' === $options['json']['input'][0]['content'][0]['text']
                && ['type' => 'audio'] === $options['json']['response_format']
                && [['voice' => 'Kore']] === $options['json']['generation_config']['speech_config'];
        }))->willReturn($response);
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::once())->method('save')->with(self::callback(static fn (AiRequests $request): bool => 'learnpath_audio' === $request->getToolName() && 2000 === $request->getTotalTokens() && 7 === $request->getUserId() && 'gemini' === $request->getAiProvider()));
        $factory = new AiProviderFactory($http, $this->settings([
            'gemini' => [
                'api_key' => 'test-key',
                'text' => ['model' => 'test'],
                'audio' => ['model' => 'gemini-3.8-flash-tts', 'voice' => 'Kore', 'token_cost' => 2000],
            ],
        ]), $repo, $this->authenticatedSecurity());
        self::assertSame(['gemini'], $factory->getProvidersForType('audio'));
        $provider = $factory->getProvider('gemini', 'audio');
        self::assertInstanceOf(GeminiAudioProvider::class, $provider);
        self::assertSame(['binary' => $wav, 'mimeType' => 'audio/wav', 'extension' => 'wav'], $provider->synthesizeSpeech('Hello learners.'));
    }

    public function testOpenAiRejectsNonAudioEvenWithSuccessfulHttpStatus(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->willReturn('<html>Not audio</html>');
        $http->expects(self::once())->method('request')->with('POST', 'https://api.openai.com/v1/audio/speech', self::callback(static fn (array $options): bool => 'Bearer test-key' === $options['headers']['Authorization'] && ['model' => 'tts-1', 'voice' => 'alloy', 'input' => 'Test narration.', 'response_format' => 'mp3'] === $options['json']))->willReturn($response);
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::once())->method('save');
        $provider = new OpenAiAudioProvider($http, $this->openAiSettings(), $repo, $this->authenticatedSecurity());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported or invalid file');
        $provider->synthesizeSpeech('Test narration.');
    }

    public function testOversizedTextIsRejectedBeforeAnyPaidRequest(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::never())->method('save');
        $provider = new OpenAiAudioProvider($http, $this->openAiSettings(), $repo, $this->authenticatedSecurity());
        $this->expectException(RuntimeException::class);
        $provider->synthesizeSpeech(str_repeat('a', 4097));
    }

    private function settings(array $config): SettingsManager
    {
        $settings = $this->createMock(SettingsManager::class);
        $settings->method('getSetting')->with('ai_helpers.ai_providers', true)->willReturn($config);

        return $settings;
    }

    private function openAiSettings(): SettingsManager
    {
        return $this->settings(['openai' => ['api_key' => 'test-key', 'audio' => ['model' => 'tts-1', 'voice' => 'alloy', 'token_cost' => 100]]]);
    }

    private function authenticatedSecurity(): Security
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);

        return $security;
    }
}
