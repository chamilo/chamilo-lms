<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Service\Ai\AiProviderErrorClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The user must learn what kind of problem happened (so they know whether to retry, shrink the file or call the
 * administrator) without ever seeing the provider's own wording, which can name endpoints, models or accounts.
 */
final class AiProviderErrorClassifierTest extends TestCase
{
    #[DataProvider('providerMessages')]
    public function testMessageIsCategorised(string $raw, string $category, int $status): void
    {
        $result = (new AiProviderErrorClassifier())->classify($raw);

        self::assertSame($category, $result['category']);
        self::assertSame($status, $result['status']);
    }

    #[DataProvider('providerMessages')]
    public function testRawDetailsNeverReachTheUserMessage(string $raw, string $category, int $status): void
    {
        $message = (new AiProviderErrorClassifier())->classify($raw)['message'];

        foreach (['sk-abc', 'org-123', 'gpt-4o', '128000', 'cURL', 'Claude'] as $leak) {
            self::assertStringNotContainsString($leak, $message);
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function providerMessages(): iterable
    {
        yield 'openai quota' => ['You exceeded your current quota, please check your plan and billing details.', 'quota', 402];

        yield 'rate limit' => ['Rate limit reached for gpt-4o in organization org-123 on tokens per min (TPM)', 'rate_limit', 429];

        yield 'context length' => ["This model's maximum context length is 128000 tokens. However, your messages resulted in 150000 tokens.", 'too_long', 413];

        yield 'claude too long' => ['prompt is too long: 250000 tokens > 200000 maximum', 'too_long', 413];

        yield 'file too large' => ['File is too large (max 32 MB)', 'file_too_large', 413];

        yield 'unsupported' => ['Unsupported media type: application/x-foo', 'unsupported_format', 415];

        yield 'upload' => ['Failed to upload document for processing.', 'upload_failed', 502];

        yield 'safety' => ['Blocked by content policy', 'content_refused', 422];

        yield 'timeout' => ['cURL error 28: Operation timed out after 30001 milliseconds', 'timeout', 504];

        yield 'bad key' => ['Incorrect API key provided: sk-abc***xyz', 'configuration', 502];

        yield 'empty' => ['Empty response from Claude.', 'empty_response', 502];

        yield 'unknown' => ['Something odd happened', 'unknown', 500];
    }

    public function testNoCategoryUsesAStatusTheSpaTreatsAsALogout(): void
    {
        foreach (self::providerMessages() as [$raw]) {
            self::assertNotContains((new AiProviderErrorClassifier())->classify($raw)['status'], [401, 403]);
        }
    }
}
