<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Controller\CStudioAiController;
use Chamilo\CoreBundle\Service\PersonalDataExport\DnsHostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The image URL comes from the AI provider: the server must not send any request to it unless every address
 * of its host is public, and an IPv6-only host is as valid as an IPv4 one.
 */
final class CStudioAiImageDownloadTest extends TestCase
{
    /**
     * @param list<string> $addresses
     */
    #[DataProvider('publicUrlProvider')]
    public function testAnImageOfAPublicHostIsDownloaded(string $url, array $addresses): void
    {
        $client = $this->httpClient();

        $this->assertSame(['image-bytes', 'image/png'], $this->download($client, $url, $addresses));
        $this->assertSame(1, $client->getRequestsCount());
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function publicUrlProvider(): iterable
    {
        yield 'IPv4 only' => ['https://images.example.org/a.png', ['93.184.216.34']];

        yield 'IPv6 only' => ['https://images.example.org/a.png', ['2606:4700::1111']];

        // The resolver finds nothing for a literal: it must not be asked.
        yield 'IPv6 literal' => ['https://[2606:4700::1111]/a.png', []];
    }

    /**
     * @param list<string> $addresses
     */
    #[DataProvider('refusedUrlProvider')]
    public function testNoRequestIsSentToARefusedHost(string $url, array $addresses, string $message): void
    {
        $client = $this->httpClient();

        try {
            $this->download($client, $url, $addresses);
            $this->fail('The image URL must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertSame(0, $client->getRequestsCount());
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function refusedUrlProvider(): iterable
    {
        $unsafe = 'The AI provider returned an unsafe image URL.';

        yield 'unresolvable' => ['https://images.example.org/a.png', [], 'The AI image host could not be resolved.'];

        yield 'private IPv6 only' => ['https://images.example.org/a.png', ['fd00::1'], $unsafe];

        yield 'public IPv4, then private IPv6' => ['https://images.example.org/a.png', ['93.184.216.34', 'fd00::1'], $unsafe];

        yield 'public IPv6, then private IPv4' => ['https://images.example.org/a.png', ['2606:4700::1111', '10.0.0.8'], $unsafe];

        yield 'IPv6 loopback literal' => ['https://[::1]/a.png', [], $unsafe];

        yield 'IPv4-mapped loopback literal' => ['https://[::ffff:127.0.0.1]/a.png', [], $unsafe];
    }

    private function httpClient(): MockHttpClient
    {
        return new MockHttpClient(new MockResponse('image-bytes', ['response_headers' => ['content-type' => 'image/png']]));
    }

    /**
     * @param list<string> $addresses
     *
     * @return array{0: string, 1: string}
     */
    private function download(MockHttpClient $client, string $url, array $addresses): array
    {
        $resolver = $this->createStub(DnsHostResolver::class);
        $resolver->method('resolve')->willReturn($addresses);

        $reflection = new ReflectionClass(CStudioAiController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('dnsHostResolver')->setValue($controller, $resolver);
        $reflection->getProperty('httpClient')->setValue($controller, $client);

        return (new ReflectionMethod($controller, 'downloadImage'))->invoke($controller, $url);
    }
}
