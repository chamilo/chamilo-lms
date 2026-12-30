<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\AiDocumentProcessProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiTextDocumentInputInterface;
use Chamilo\CoreBundle\AiProvider\AnthropicProvider;
use Chamilo\CoreBundle\AiProvider\ClaudeProvider;
use Chamilo\CoreBundle\AiProvider\DeepSeekProvider;
use Chamilo\CoreBundle\AiProvider\GeminiProvider;
use Chamilo\CoreBundle\AiProvider\GrokProvider;
use Chamilo\CoreBundle\AiProvider\MistralProvider;
use Chamilo\CoreBundle\AiProvider\OpenAiProvider;
use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;

/** Every HTTP request is mocked: no network and no API key is used. */
final class AiDocumentInputProvidersTest extends TestCase
{
    private const string PDF = "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF";
    private const string PROMPT = 'Summarize this document';

    /**
     * @var list<array{method:string,url:string,options:array<string,mixed>,body:string}>
     */
    private array $requests = [];

    /**
     * @var list<AiRequests>
     */
    private array $saved = [];

    public function testClaudeSendsPdfAsBase64DocumentBlock(): void
    {
        $provider = $this->makeClaude(ClaudeProvider::class, 'claude', [
            [
                'content' => [['type' => 'text', 'text' => ' Hello PDF ']],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ],
        ]);

        $result = $provider->generateTextFromDocument(self::PROMPT, 'tool_x', 'a.pdf', 'application/pdf', self::PDF);

        self::assertSame('Hello PDF', $result);
        self::assertCount(1, $this->requests);
        $req = $this->requests[0];
        self::assertSame('https://api.anthropic.com/v1/messages', $req['url']);
        self::assertSame('sk-test', $this->header($req, 'x-api-key'));
        self::assertSame('2023-06-01', $this->header($req, 'anthropic-version'));
        $json = json_decode($req['body'], true);
        self::assertSame('claude-test', $json['model']);
        self::assertSame('user', $json['messages'][0]['role']);
        self::assertSame([
            ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode(self::PDF)]],
            ['type' => 'text', 'text' => self::PROMPT],
        ], $json['messages'][0]['content']);
        self::assertCount(1, $this->saved);
        self::assertSame('tool_x', $this->saved[0]->getToolName());
        self::assertSame(15, $this->saved[0]->getTotalTokens());
    }

    public function testAnthropicInheritsDocumentInputAndUsesDocumentConfigBlock(): void
    {
        $provider = $this->makeClaude(AnthropicProvider::class, 'anthropic', [
            ['content' => [['type' => 'text', 'text' => 'ok']]],
        ], ['document' => ['model' => 'claude-doc', 'url' => 'https://example.test/v1/messages', 'max_tokens' => 4000]]);

        self::assertInstanceOf(AiTextDocumentInputInterface::class, $provider);
        self::assertSame('ok', $provider->generateTextFromDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertSame('https://example.test/v1/messages', $this->requests[0]['url']);
        $json = json_decode($this->requests[0]['body'], true);
        self::assertSame('claude-doc', $json['model']);
        self::assertSame(4000, $json['max_tokens']);
    }

    public function testClaudeErrorAndUnsupportedType(): void
    {
        $provider = $this->makeClaude(ClaudeProvider::class, 'claude', [
            ['error' => ['type' => 'invalid_request_error', 'message' => 'bad pdf']],
        ]);

        self::assertSame('Error: Unsupported document type.', $provider->generateTextFromDocument(self::PROMPT, 't', 'a.txt', 'text/plain', 'abc'));
        self::assertCount(0, $this->requests);

        self::assertSame('Error: bad pdf', $provider->generateTextFromDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF, []));
        self::assertCount(0, $this->saved);
    }

    public function testGeminiSendsPdfAsInlineData(): void
    {
        $provider = $this->makeGemini([
            [
                'candidates' => [['content' => ['parts' => [['text' => 'Gemini says hi']]]]],
                'usageMetadata' => ['promptTokenCount' => 7, 'candidatesTokenCount' => 3, 'totalTokenCount' => 10],
            ],
        ]);

        $result = $provider->generateTextFromDocument(self::PROMPT, 'tool_g', 'a.pdf', 'application/pdf', self::PDF);

        self::assertSame('Gemini says hi', $result);
        $req = $this->requests[0];
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-test:generateContent', $req['url']);
        self::assertSame('gk-test', $this->header($req, 'x-goog-api-key'));
        $json = json_decode($req['body'], true);
        self::assertSame([[
            'role' => 'user',
            'parts' => [
                ['inline_data' => ['mime_type' => 'application/pdf', 'data' => base64_encode(self::PDF)]],
                ['text' => self::PROMPT],
            ],
        ]], $json['contents']);
        self::assertSame(10, $this->saved[0]->getTotalTokens());
    }

    public function testGeminiErrorPaths(): void
    {
        $provider = $this->makeGemini([
            ['error' => ['code' => 400, 'message' => 'Request payload size exceeds the limit']],
        ]);

        self::assertSame('Error: Unsupported document type.', $provider->generateTextFromDocument(self::PROMPT, 't', 'a.docx', 'application/msword', 'abc'));
        self::assertSame(
            'Error: Request payload size exceeds the limit',
            $provider->generateTextFromDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF)
        );
        self::assertCount(0, $this->saved);
    }

    public function testMistralSendsPdfAsDocumentUrlDataUri(): void
    {
        $provider = $this->makeMistral([
            [
                'choices' => [['message' => ['content' => 'Mistral reply']]],
                'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 2, 'total_tokens' => 6],
            ],
        ]);

        $result = $provider->generateTextFromDocument(self::PROMPT, 'tool_m', 'a.pdf', 'application/pdf', self::PDF);

        self::assertSame('Mistral reply', $result);
        $req = $this->requests[0];
        self::assertSame('https://api.mistral.ai/v1/chat/completions', $req['url']);
        self::assertSame('Bearer mk-test', $this->header($req, 'authorization'));
        $json = json_decode($req['body'], true);
        self::assertSame('mistral-test', $json['model']);
        self::assertSame([
            ['type' => 'text', 'text' => self::PROMPT],
            ['type' => 'document_url', 'document_url' => 'data:application/pdf;base64,'.base64_encode(self::PDF)],
        ], $json['messages'][0]['content']);
        self::assertSame(6, $this->saved[0]->getTotalTokens());
    }

    public function testMistralErrorPaths(): void
    {
        $provider = $this->makeMistral([['error' => ['message' => 'quota exceeded']]]);

        self::assertSame('Error: Unsupported document type.', $provider->generateTextFromDocument(self::PROMPT, 't', 'a.png', 'image/png', 'abc'));
        self::assertSame('Error: quota exceeded', $provider->generateTextFromDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertCount(0, $this->saved);
    }

    public function testGrokUploadsReferencesThenDeletesTheFile(): void
    {
        $provider = $this->makeGrok([
            ['id' => 'file_abc'],
            [
                'output' => [
                    ['type' => 'reasoning', 'summary' => []],
                    ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => ' Grok answer ']]],
                ],
                'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
            ],
            ['id' => 'file_abc', 'deleted' => true],
        ]);

        $result = $provider->processDocument(self::PROMPT, 'tool_k', 'a.pdf', 'application/pdf', self::PDF);

        self::assertSame('Grok answer', $result);
        self::assertCount(3, $this->requests);

        [$upload, $respond, $delete] = $this->requests;
        self::assertSame('POST', $upload['method']);
        self::assertSame('https://api.grok.com/v1/files', $upload['url']);
        self::assertSame('Bearer xk-test', $this->header($upload, 'authorization'));
        self::assertStringContainsString('multipart/form-data', (string) $this->header($upload, 'content-type'));
        self::assertLessThan(strpos($upload['body'], 'name="file"'), strpos($upload['body'], 'name="purpose"'));
        self::assertStringContainsString("assistants\r\n", $upload['body']);
        self::assertStringContainsString('filename="a.pdf"', $upload['body']);
        self::assertStringContainsString(self::PDF, $upload['body']);

        self::assertSame('https://api.grok.com/v1/responses', $respond['url']);
        $json = json_decode($respond['body'], true);
        self::assertSame('grok-test', $json['model']);
        self::assertFalse($json['store'], 'The response must not be stored by the provider.');
        self::assertSame([[
            'role' => 'user',
            'content' => [
                ['type' => 'input_text', 'text' => self::PROMPT],
                ['type' => 'input_file', 'file_id' => 'file_abc'],
            ],
        ]], $json['input']);

        self::assertSame('DELETE', $delete['method']);
        self::assertSame('https://api.grok.com/v1/files/file_abc', $delete['url']);
        self::assertSame(12, $this->saved[0]->getTotalTokens());
    }

    public function testOpenAiUploadsWithAnExpiryThenDeletesTheFile(): void
    {
        $provider = $this->makeOpenAi([
            ['id' => 'file_oa'],
            ['output_text' => 'OpenAI answer', 'usage' => ['input_tokens' => 5, 'output_tokens' => 2, 'total_tokens' => 7]],
            ['id' => 'file_oa', 'deleted' => true],
        ]);

        self::assertSame('OpenAI answer', $provider->processDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertCount(3, $this->requests);

        [$upload, , $delete] = $this->requests;
        self::assertSame('https://api.openai.com/v1/files', $upload['url']);
        self::assertStringContainsString('name="expires_after[anchor]"', $upload['body']);
        self::assertStringContainsString("created_at\r\n", $upload['body']);
        self::assertStringContainsString('name="expires_after[seconds]"', $upload['body']);
        self::assertStringContainsString("3600\r\n", $upload['body']);

        self::assertFalse(json_decode($this->requests[1]['body'], true)['store'], 'The response must not be stored by the provider.');

        self::assertSame('DELETE', $delete['method']);
        self::assertSame('https://api.openai.com/v1/files/file_oa', $delete['url']);
        self::assertSame('Bearer ok-test', $this->header($delete, 'authorization'));
    }

    public function testOpenAiImageDescriptionForSearchIsNotStoredByTheProvider(): void
    {
        $provider = $this->makeOpenAi([['output_text' => 'A diagram of the solar system', 'usage' => ['total_tokens' => 3]]]);

        self::assertSame('A diagram of the solar system', $provider->extractSearchableMediaText('a.png', 'image/png', 'PNGDATA', 'image'));
        self::assertFalse(json_decode($this->requests[0]['body'], true)['store'], 'The response must not be stored by the provider.');
    }

    public function testOpenAiDeletesTheFileEvenWhenTheAnswerFails(): void
    {
        $provider = $this->makeOpenAi([
            ['id' => 'file_oe'],
            ['error' => ['message' => 'model not found']],
            [],
        ]);

        self::assertSame('Error: model not found', $provider->processDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertSame('DELETE', $this->requests[2]['method']);
        self::assertSame('https://api.openai.com/v1/files/file_oe', $this->requests[2]['url']);
    }

    public function testOpenAiDeletesTheFileWhenItsOwnConfigurationIsMissing(): void
    {
        $provider = new OpenAiProvider(...$this->deps('openai', ['api_key' => 'ok-test'], [['id' => 'file_oc'], []]));

        self::assertStringStartsWith('Error:', (string) $provider->processDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertSame('DELETE', $this->requests[1]['method']);
        self::assertSame('https://api.openai.com/v1/files/file_oc', $this->requests[1]['url']);
    }

    public function testGrokUsesDocumentProcessConfigAndDeletesFileOnApiError(): void
    {
        $provider = $this->makeGrok([
            ['id' => 'file_err'],
            ['error' => ['message' => 'model not found']],
            [],
        ], ['document_process' => ['url' => 'https://example.test/v1/responses', 'model' => 'grok-doc', 'max_output_tokens' => 777]]);

        self::assertSame('Error: model not found', $provider->processDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertSame('https://example.test/v1/responses', $this->requests[1]['url']);
        $json = json_decode($this->requests[1]['body'], true);
        self::assertSame('grok-doc', $json['model']);
        self::assertSame(777, $json['max_output_tokens']);
        self::assertSame('DELETE', $this->requests[2]['method']);
        self::assertCount(0, $this->saved);
    }

    public function testGrokUploadFailureAndUnsupportedType(): void
    {
        $provider = $this->makeGrok([['error' => ['message' => 'nope']]]);

        self::assertSame('Error: Unsupported document type.', $provider->processDocument(self::PROMPT, 't', 'a.txt', 'text/plain', 'abc'));
        self::assertCount(0, $this->requests);
        self::assertSame('Error: Failed to upload document for processing.', $provider->processDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertCount(1, $this->requests);
    }

    public function testDeepSeekUploadsForParsingThenChatsWithFileId(): void
    {
        $provider = $this->makeDeepSeek([
            ['id' => 'ds_file_1'],
            [
                'choices' => [['message' => ['content' => ' DeepSeek answer ']]],
                'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 1, 'total_tokens' => 10],
            ],
        ]);

        $result = $provider->processDocument(self::PROMPT, 'tool_d', 'a.pdf', 'application/pdf', self::PDF);

        self::assertSame('DeepSeek answer', $result);
        self::assertCount(2, $this->requests);

        [$upload, $chat] = $this->requests;
        self::assertSame('https://api.deepseek.com/files', $upload['url']);
        self::assertSame('Bearer dk-test', $this->header($upload, 'authorization'));
        self::assertLessThan(strpos($upload['body'], 'name="file"'), strpos($upload['body'], 'name="purpose"'));
        self::assertStringContainsString("rich_layout_recognition\r\n", $upload['body']);
        self::assertStringContainsString(self::PDF, $upload['body']);
        self::assertGreaterThanOrEqual(150.0, (float) $upload['options']['timeout']);

        self::assertSame('https://api.deepseek.com/chat/completions', $chat['url']);
        $json = json_decode($chat['body'], true);
        self::assertSame('deepseek-flash', $json['model']);
        self::assertSame([[
            'role' => 'user',
            'content' => [
                ['type' => 'file', 'file_id' => 'ds_file_1'],
                ['type' => 'text', 'text' => self::PROMPT],
            ],
        ]], $json['messages']);
        self::assertSame(10, $this->saved[0]->getTotalTokens());
    }

    public function testDeepSeekErrorPaths(): void
    {
        $provider = $this->makeDeepSeek([
            ['id' => 'ds_file_2'],
            ['error' => ['message' => 'file parsing failed']],
        ]);

        self::assertSame('Error: Unsupported document type.', $provider->processDocument(self::PROMPT, 't', 'a.csv', 'text/csv', 'a,b'));
        self::assertSame('Error: file parsing failed', $provider->processDocument(self::PROMPT, 't', 'a.pdf', 'application/pdf', self::PDF));
        self::assertCount(0, $this->saved);
    }

    public function testProvidersImplementTheExpectedInterfaces(): void
    {
        self::assertContains(AiTextDocumentInputInterface::class, class_implements(ClaudeProvider::class));
        self::assertContains(AiTextDocumentInputInterface::class, class_implements(GeminiProvider::class));
        self::assertContains(AiTextDocumentInputInterface::class, class_implements(MistralProvider::class));
        self::assertContains(AiDocumentProcessProviderInterface::class, class_implements(GrokProvider::class));
        self::assertContains(AiDocumentProcessProviderInterface::class, class_implements(DeepSeekProvider::class));
    }

    /**
     * @param class-string<ClaudeProvider> $class
     * @param list<array<string, mixed>>   $responses
     * @param array<string, mixed>         $extra
     */
    private function makeClaude(string $class, string $key, array $responses, array $extra = []): ClaudeProvider
    {
        return new $class(...$this->deps($key, ['api_key' => 'sk-test', 'text' => ['model' => 'claude-test', 'max_tokens' => 1500]] + $extra, $responses));
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function makeGemini(array $responses): GeminiProvider
    {
        return new GeminiProvider(...$this->deps('gemini', ['api_key' => 'gk-test', 'text' => ['model' => 'gemini-test']], $responses));
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function makeMistral(array $responses): MistralProvider
    {
        return new MistralProvider(...$this->deps('mistral', ['api_key' => 'mk-test', 'text' => ['model' => 'mistral-test']], $responses));
    }

    /**
     * @param list<array<string, mixed>> $responses
     * @param array<string, mixed>       $extra
     */
    private function makeGrok(array $responses, array $extra = []): GrokProvider
    {
        return new GrokProvider(...$this->deps('grok', ['api_key' => 'xk-test', 'text' => ['model' => 'grok-test']] + $extra, $responses));
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function makeOpenAi(array $responses): OpenAiProvider
    {
        return new OpenAiProvider(...$this->deps('openai', ['api_key' => 'ok-test', 'document_process' => ['model' => 'gpt-test']], $responses));
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function makeDeepSeek(array $responses): DeepSeekProvider
    {
        return new DeepSeekProvider(...$this->deps('deepseek', ['api_key' => 'dk-test', 'text' => ['model' => 'deepseek-chat']], $responses));
    }

    /**
     * @param array<string, mixed>       $providerConfig
     * @param list<array<string, mixed>> $responses
     *
     * @return array{httpClient:MockHttpClient,settingsManager:SettingsManager,aiRequestsRepository:AiRequestsRepository,security:Security}
     */
    private function deps(string $key, array $providerConfig, array $responses): array
    {
        $this->requests = [];
        $this->saved = [];

        $queue = $responses;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'options' => $options,
                'body' => $this->readBody($options['body'] ?? ''),
            ];
            $payload = array_shift($queue) ?? [];

            return new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR), [
                'http_code' => isset($payload['error']) ? 400 : 200,
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });

        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn([$key => $providerConfig]);

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(42);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $repo = $this->createStub(AiRequestsRepository::class);
        $repo->method('save')->willReturnCallback(function (AiRequests $request): void {
            $this->saved[] = $request;
        });

        return [
            'httpClient' => $client,
            'settingsManager' => $settings,
            'aiRequestsRepository' => $repo,
            'security' => $security,
        ];
    }

    private function readBody(mixed $body): string
    {
        if ($body instanceof Closure) {
            $out = '';
            while ('' !== ($chunk = $body(16372))) {
                $out .= $chunk;
            }

            return $out;
        }

        return \is_string($body) ? $body : '';
    }

    /**
     * @param array{method:string,url:string,options:array<string,mixed>,body:string} $request
     */
    private function header(array $request, string $name): ?string
    {
        $values = $request['options']['normalized_headers'][strtolower($name)] ?? null;
        if (!\is_array($values) || [] === $values) {
            return null;
        }

        return trim((string) substr((string) $values[0], \strlen($name) + 1));
    }
}
