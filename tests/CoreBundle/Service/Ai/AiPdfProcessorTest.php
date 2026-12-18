<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\AiProvider\AiDocumentProcessProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\AiProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiTextDocumentInputInterface;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Service\Ai\AiPdfProcessingException;
use Chamilo\CoreBundle\Service\Ai\AiPdfProcessor;
use Chamilo\CoreBundle\Service\Ai\PdfTextExtractor;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The order setting decides which method reads the PDF first (so an admin can trade cost for fidelity), and a
 * failing or unsupported method must fall through to the next one instead of ending the request.
 */
final class AiPdfProcessorTest extends TestCase
{
    public function testDefaultOrderPrefersTheProviderDocumentApi(): void
    {
        $processor = $this->processor('', docApi: $this->docApi('from document api'), textApi: $this->textApi('from text api'));

        $result = $processor->process('Prompt', 'tool', 'a.pdf', $this->pdf(), 'p');

        self::assertSame(['text' => 'from document api', 'method' => AiPdfProcessor::METHOD_DOCUMENT_API], $result);
    }

    public function testConfiguredOrderIsHonoured(): void
    {
        $processor = $this->processor('local_parser,text_api,document_api', docApi: $this->docApi('doc'), textApi: $this->textApi('text'));

        self::assertSame(['local_parser', 'text_api', 'document_api'], $processor->getAvailableMethods('p'));
        self::assertSame('local_parser', $processor->process('Prompt', 'tool', 'a.pdf', $this->pdf(), 'p')['method']);
    }

    public function testDamagedSettingNeverDisablesAMethod(): void
    {
        $processor = $this->processor('bogus,text_api,text_api');

        self::assertSame(['text_api', 'document_api', 'local_parser'], $processor->getMethodOrder());
    }

    public function testFailingMethodFallsThroughToTheNextOne(): void
    {
        $processor = $this->processor('', docApi: $this->docApi('Error: quota exceeded'), textApi: $this->textApi('from text api'));

        self::assertSame('text_api', $processor->process('Prompt', 'tool', 'a.pdf', $this->pdf(), 'p')['method']);
    }

    public function testLocalParserSendsTheExtractedTextToTheTextProvider(): void
    {
        $textApi = $this->textApi('unused');
        $processor = $this->processor('local_parser', textApi: $textApi);

        $result = $processor->process('Prompt', 'tool', 'a.pdf', $this->pdf(), 'p');

        self::assertSame('local_parser', $result['method']);
        self::assertStringContainsString('Venus is the hottest planet', $textApi->lastPrompt);
        self::assertSame('tool_text', $textApi->lastOptions['tool']);
    }

    public function testProviderErrorWinsOverLocalExtractionFailure(): void
    {
        $processor = $this->processor('document_api,local_parser,text_api', docApi: $this->docApi('Error: bad key'), textApi: $this->textApi('Error: bad key'));

        try {
            $processor->process('Prompt', 'tool', 'a.pdf', file_get_contents(__DIR__.'/Fixtures/pdf/scanned.pdf'), 'p');
            self::fail('Expected an exception.');
        } catch (AiPdfProcessingException $e) {
            self::assertSame('Error: bad key', $e->providerError);
            self::assertNotNull($e->extraction);
        }
    }

    public function testProviderWithoutTextServiceHasNoUsableMethod(): void
    {
        $processor = $this->processor('');

        self::assertSame([], $processor->getAvailableMethods('p'));
        $this->expectException(AiPdfProcessingException::class);
        $processor->process('Prompt', 'tool', 'a.pdf', $this->pdf(), 'p');
    }

    private function pdf(): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/pdf/text.pdf');
    }

    private function docApi(string $answer): AiDocumentProcessProviderInterface
    {
        return new class($answer) implements AiDocumentProcessProviderInterface {
            public function __construct(
                private readonly string $answer
            ) {}

            public function processDocument(string $prompt, string $toolName, string $filename, string $mimeType, string $binaryContent, array $options = []): ?string
            {
                return $this->answer;
            }
        };
    }

    private function textApi(string $answer): object
    {
        return new class($answer) implements AiProviderInterface, AiTextDocumentInputInterface {
            public string $lastPrompt = '';
            public array $lastOptions = [];

            public function __construct(
                private readonly string $answer
            ) {}

            public function generateText(string $prompt, array $options = []): string
            {
                $this->lastPrompt = $prompt;
                $this->lastOptions = $options;

                return $this->answer;
            }

            public function generateTextFromDocument(string $prompt, string $toolName, string $filename, string $mimeType, string $binaryContent, array $options = []): ?string
            {
                return $this->answer;
            }

            public function generateQuestions(string $topic, int $numQuestions, string $questionType, string $language): ?string
            {
                return null;
            }

            public function generateLearnPath(string $topic, int $chaptersCount, string $language, int $wordsCount, bool $addTests, int $numQuestions): ?array
            {
                return null;
            }

            public function gradeOpenAnswer(string $prompt, string $toolName): ?string
            {
                return null;
            }

            public function chat(array $messages, array $options = []): string
            {
                return $this->answer;
            }
        };
    }

    private function processor(string $order, ?object $docApi = null, ?object $textApi = null): AiPdfProcessor
    {
        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn($order);

        // AiProviderFactory is final: build a real one with no configured provider, then register the fakes.
        $factory = new AiProviderFactory(
            new MockHttpClient(),
            $settings,
            $this->createStub(AiRequestsRepository::class),
            $this->createStub(Security::class)
        );

        $providers = [];
        $byType = [];
        foreach (['document_process' => $docApi, 'text' => $textApi] as $type => $provider) {
            if (null !== $provider) {
                $providers['p'][$type] = $provider;
                $byType[$type]['p'] = $provider;
            }
        }
        (new ReflectionProperty(AiProviderFactory::class, 'providers'))->setValue($factory, $providers);
        (new ReflectionProperty(AiProviderFactory::class, 'providersByType'))->setValue($factory, $byType);

        return new AiPdfProcessor($factory, $settings, new PdfTextExtractor());
    }
}
