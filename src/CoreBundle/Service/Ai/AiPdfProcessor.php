<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\AiProvider\AiDocumentProcessProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\AiTextDocumentInputInterface;
use Chamilo\CoreBundle\Settings\SettingsManager;
use InvalidArgumentException;
use Throwable;
use TypeError;

/**
 * Sends a PDF and a prompt to an AI provider, trying the methods in the order of the
 * "ai_helpers.pdf_processing_order" setting:
 *
 * - document_api: the provider's dedicated document service ("document_process" in the providers config);
 * - text_api: the provider's text service, with the PDF attached to the message;
 * - local_parser: the text is extracted on this server and only the text goes to the provider's text service.
 *
 * A method the provider does not support, or that fails, is skipped and the next one is tried.
 */
final class AiPdfProcessor
{
    public const string METHOD_DOCUMENT_API = 'document_api';
    public const string METHOD_TEXT_API = 'text_api';
    public const string METHOD_LOCAL_PARSER = 'local_parser';

    public const array METHODS = [self::METHOD_DOCUMENT_API, self::METHOD_TEXT_API, self::METHOD_LOCAL_PARSER];

    public function __construct(
        private readonly AiProviderFactory $aiProviderFactory,
        private readonly SettingsManager $settingsManager,
        private readonly PdfTextExtractor $pdfTextExtractor,
    ) {}

    /**
     * The configured order. Unknown names are dropped and missing methods are appended, so a damaged value never
     * disables a method.
     *
     * @return list<string>
     */
    public function getMethodOrder(): array
    {
        $configured = (string) $this->settingsManager->getSetting('ai_helpers.pdf_processing_order', true);

        $order = [];
        foreach (explode(',', $configured) as $method) {
            $method = trim($method);
            if (\in_array($method, self::METHODS, true) && !\in_array($method, $order, true)) {
                $order[] = $method;
            }
        }

        return array_values(array_unique(array_merge($order, self::METHODS)));
    }

    /**
     * The methods that can run with this provider (null = the default provider), in the configured order.
     *
     * @return list<string>
     */
    public function getAvailableMethods(?string $providerName): array
    {
        return array_values(array_filter(
            $this->getMethodOrder(),
            fn (string $method): bool => $this->isMethodAvailable($method, $providerName)
        ));
    }

    /**
     * @param array<string, mixed> $options passed to the provider, plus the keys used by generateText()
     *
     * @return array{text: string, method: string}
     *
     * @throws AiPdfProcessingException when no method gave a result
     */
    public function process(
        string $prompt,
        string $toolName,
        string $filename,
        string $pdfBinary,
        ?string $providerName,
        array $options = [],
        int $maxTextChars = 20000,
    ): array {
        $providerError = '';
        $extraction = null;

        foreach ($this->getAvailableMethods($providerName) as $method) {
            try {
                if (self::METHOD_LOCAL_PARSER === $method) {
                    $result = $this->runLocalParser($prompt, $toolName, $pdfBinary, $providerName, $options, $maxTextChars);
                } else {
                    $result = $this->runProviderMethod($method, $prompt, $toolName, $filename, $pdfBinary, $providerName, $options);
                }
            } catch (PdfTextExtractionException $e) {
                $extraction = $e;
                error_log('[AI][pdf] '.$method.' failed: '.$e->getMessage());

                continue;
            } catch (Throwable $e) {
                $providerError = 'Error: '.$e->getMessage();
                error_log('[AI][pdf] '.$method.' threw: '.$e->getMessage());

                continue;
            }

            $result = trim($result);
            if ('' !== $result && !str_starts_with($result, 'Error:')) {
                return ['text' => $result, 'method' => $method];
            }

            $providerError = '' !== $result ? $result : 'Error: AI request returned an empty response.';
            error_log('[AI][pdf] '.$method.' returned: '.$providerError);
        }

        throw new AiPdfProcessingException($providerError, $extraction);
    }

    private function isMethodAvailable(string $method, ?string $providerName): bool
    {
        return match ($method) {
            self::METHOD_DOCUMENT_API => $this->getDocumentProcessProvider($providerName) instanceof AiDocumentProcessProviderInterface,
            self::METHOD_TEXT_API => $this->getTextProvider($providerName) instanceof AiTextDocumentInputInterface,
            self::METHOD_LOCAL_PARSER => null !== $this->getTextProvider($providerName),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runProviderMethod(
        string $method,
        string $prompt,
        string $toolName,
        string $filename,
        string $pdfBinary,
        ?string $providerName,
        array $options,
    ): string {
        $provider = self::METHOD_DOCUMENT_API === $method
            ? $this->getDocumentProcessProvider($providerName)
            : $this->getTextProvider($providerName);

        if ($provider instanceof AiDocumentProcessProviderInterface && self::METHOD_DOCUMENT_API === $method) {
            return (string) $provider->processDocument($prompt, $toolName, $filename, 'application/pdf', $pdfBinary, $options);
        }

        if ($provider instanceof AiTextDocumentInputInterface) {
            return (string) $provider->generateTextFromDocument($prompt, $toolName, $filename, 'application/pdf', $pdfBinary, $options);
        }

        return 'Error: Selected AI provider does not support PDF processing.';
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runLocalParser(
        string $prompt,
        string $toolName,
        string $pdfBinary,
        ?string $providerName,
        array $options,
        int $maxTextChars,
    ): string {
        $provider = $this->getTextProvider($providerName);
        if (!\is_object($provider) || !method_exists($provider, 'generateText')) {
            return 'Error: Selected AI provider does not support text generation.';
        }

        ['text' => $text, 'truncated' => $truncated] = $this->pdfTextExtractor->extract($pdfBinary, $maxTextChars);

        $fullPrompt = $prompt
            ."\n\nDocument content (plain text):\n"
            .$text
            .($truncated ? "\n\n[Content truncated]" : '');

        $options['tool'] = $toolName.'_text';

        try {
            return (string) $provider->generateText($fullPrompt, $options);
        } catch (TypeError) {
            return (string) $provider->generateText($fullPrompt, (string) ($options['language'] ?? ''));
        }
    }

    private function getDocumentProcessProvider(?string $providerName): ?object
    {
        return $this->findProvider($providerName, 'document_process');
    }

    private function getTextProvider(?string $providerName): ?object
    {
        return $this->findProvider($providerName, 'text');
    }

    private function findProvider(?string $providerName, string $serviceType): ?object
    {
        try {
            return $this->aiProviderFactory->getProvider($providerName, $serviceType);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
