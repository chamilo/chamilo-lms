<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\OpenAiAudioProvider;
use Chamilo\CoreBundle\AiProvider\OpenAiRealtimeSpeech;
use Chamilo\CoreBundle\AiProvider\WebSocketConnection;
use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use const PHP_BINARY;

/** Everything runs against a local mock WebSocket server: no credentials and no network. */
final class OpenAiRealtimeSpeechTest extends TestCase
{
    private string $log = '';

    /**
     * @var resource|null
     */
    private $process;

    protected function tearDown(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ('' !== $this->log && is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testNarratesVerbatimAndReassemblesEveryFrameShape(): void
    {
        $endpoint = $this->startServer('ok');
        $pcm = (new OpenAiRealtimeSpeech())->synthesize('secret-key', 'gpt-realtime-2.1-mini', 'marin', 'Hello learners.', 1_000_000, ['OpenAI-Project' => 'proj_1'], $endpoint);

        // Small frame, a message split over two frames after a ping, and a 64-bit-length frame.
        self::assertSame('AAAABBBB'.str_repeat('C', 60000), $pcm);

        $seen = json_decode((string) file_get_contents($this->log), true);
        self::assertStringContainsString('Authorization: Bearer secret-key', $seen['request']);
        self::assertStringContainsString('OpenAI-Project: proj_1', $seen['request']);
        self::assertStringContainsString('model=gpt-realtime-2.1-mini', $seen['request']);
        self::assertSame(['session.update', 'conversation.item.create', 'response.create'], array_column($seen['events'], 'type'));
        // Intent: a conversational model must be told to read, never to answer.
        self::assertSame('marin', $seen['events'][0]['session']['audio']['output']['voice']);
        self::assertSame(['audio'], $seen['events'][0]['session']['output_modalities']);
        self::assertStringContainsString('Never answer', $seen['events'][0]['session']['instructions']);
        self::assertSame('Hello learners.', $seen['events'][1]['item']['content'][0]['text']);
    }

    public function testProviderWrapsPcmInAWavFileAndRecordsQuota(): void
    {
        $realtime = new class extends OpenAiRealtimeSpeech {
            public array $args = [];

            public function synthesize(string $apiKey, string $model, string $voice, string $text, int $maxBytes, array $headers = [], string $endpoint = self::ENDPOINT): string
            {
                $this->args = [$apiKey, $model, $voice, $text];

                return str_repeat("\x01\x00", 2400);
            }
        };
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::once())->method('save')->with(self::callback(static fn (AiRequests $r): bool => 2000 === $r->getTotalTokens() && 'gpt-realtime-2.1-mini' === $r->getAiModel() && 'openai' === $r->getAiProvider()));
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $provider = new OpenAiAudioProvider($http, $this->settings(['model' => 'gpt-realtime-2.1-mini', 'url' => 'wss://api.openai.com/v1/realtime', 'voice' => 'marin', 'token_cost' => 2000]), $repo, $this->security(), $realtime);

        $audio = $provider->synthesizeSpeech('Hello learners.');

        self::assertSame(['test-key', 'gpt-realtime-2.1-mini', 'marin', 'Hello learners.'], $realtime->args);
        self::assertSame('wav', $audio['extension']);
        self::assertSame('RIFF', substr($audio['binary'], 0, 4));
        self::assertSame(44 + 4800, \strlen($audio['binary']));
    }

    public function testRealtimeModelNeverFallsBackToTheLegacySpeechEndpointAndForeignUrlsAreRefused(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $factory = new AiProviderFactory($http, $this->settings(['model' => 'gpt-realtime-2.1-mini', 'url' => 'wss://example.org/v1/realtime', 'voice' => 'marin', 'token_cost' => 1]), $this->createStub(AiRequestsRepository::class), $this->security());
        // The API key must never be sent to a host that is not OpenAI's.
        self::assertSame([], $factory->getProvidersForType('audio'));
    }

    #[DataProvider('failureProvider')]
    public function testFailuresAreReportedWithoutLeakingProviderMessages(string $scenario, string $expected): void
    {
        $endpoint = $this->startServer($scenario);

        try {
            (new OpenAiRealtimeSpeech())->synthesize('k', 'gpt-realtime-2.1-mini', 'marin', 'Hi', 'oversize' === $scenario ? 1000 : 1_000_000, [], $endpoint);
            self::fail('An exception was expected.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertStringNotContainsString('secret detail', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failureProvider(): iterable
    {
        yield 'api error is reported by code only' => ['error', 'invalid_model'];

        yield 'incomplete response' => ['failed', 'did not complete'];

        yield 'server closes early' => ['closed', 'before the audio was complete'];

        yield 'audio over the size limit' => ['oversize', 'exceeds the maximum'];

        yield 'forged handshake' => ['badaccept', 'could not be verified'];
    }

    public function testHandshakeHeadersCannotBeUsedToInjectRequests(): void
    {
        $this->expectException(RuntimeException::class);
        WebSocketConnection::connect('ws://127.0.0.1:1/x', ["X-Test\r\nEvil" => 'v'], 1.0);
    }

    private function startServer(string $scenario): string
    {
        $this->log = tempnam(sys_get_temp_dir(), 'rt');
        $this->process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/realtime_mock_server.php', $scenario, $this->log], [1 => ['pipe', 'w']], $pipes);
        $port = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $port);

        return 'ws://127.0.0.1:'.$port.'/v1/realtime';
    }

    private function settings(array $audio): SettingsManager
    {
        $settings = $this->createMock(SettingsManager::class);
        $settings->method('getSetting')->with('ai_helpers.ai_providers', true)->willReturn(['openai' => ['api_key' => 'test-key', 'text' => ['model' => 'x'], 'audio' => $audio]]);

        return $settings;
    }

    private function security(): Security
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return $security;
    }
}
