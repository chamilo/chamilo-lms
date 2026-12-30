<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\OpenAiProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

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
}
