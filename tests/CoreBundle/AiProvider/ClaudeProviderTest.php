<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\ClaudeProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class ClaudeProviderTest extends TestCase
{
    #[DataProvider('modelProvider')]
    public function testSamplingParametersAreOnlySentToModelsThatAcceptThem(string $model, bool $sent): void
    {
        $provider = (new ReflectionClass(ClaudeProvider::class))->newInstanceWithoutConstructor();
        $build = new ReflectionMethod(ClaudeProvider::class, 'buildMessagesPayload');

        $payload = $build->invoke($provider, [['role' => 'user', 'content' => 'Hi']], $model, 0.7, 500, ['top_p' => 0.9, 'top_k' => 5]);

        self::assertSame($sent, isset($payload['temperature']));
        self::assertSame($sent, isset($payload['top_p']));
        self::assertSame($sent, isset($payload['top_k']));
        self::assertSame(500, $payload['max_tokens']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function modelProvider(): iterable
    {
        // Anthropic documents that these models must be sent without sampling parameters.
        yield 'haiku 5.5' => ['claude-haiku-5-5', false];

        yield 'sonnet 5' => ['claude-sonnet-5', false];

        yield 'fable 5.2' => ['claude-fable-5-2', false];

        yield 'opus 4.7' => ['claude-opus-4-7', false];

        yield 'opus 4.8' => ['claude-opus-4-8', false];

        yield 'sonnet 4.6 still accepts them' => ['claude-sonnet-4-6', true];

        yield 'haiku 4.5 still accepts them' => ['claude-haiku-4-5', true];
    }
}
