<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Controller\OpenGraphController;
use Chamilo\CoreBundle\Service\PersonalDataExport\DnsHostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The server fetches the page of the link: a host is safe only when every address it may connect to is
 * public, and an IPv6-only host is as valid as an IPv4 one.
 */
final class OpenGraphUrlSafetyTest extends TestCase
{
    /**
     * @param list<string> $addresses
     */
    #[DataProvider('hostProvider')]
    public function testAHostIsSafeOnlyWhenAllItsAddressesArePublic(array $addresses, bool $expected): void
    {
        $resolver = $this->createStub(DnsHostResolver::class);
        $resolver->method('resolve')->willReturn($addresses);

        $reflection = new ReflectionClass(OpenGraphController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('dnsHostResolver')->setValue($controller, $resolver);

        $isUrlSafe = new ReflectionMethod($controller, 'isUrlSafe');

        $this->assertSame($expected, $isUrlSafe->invoke($controller, 'github.com'));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: bool}>
     */
    public static function hostProvider(): iterable
    {
        yield 'IPv4 only' => [['93.184.216.34'], true];

        yield 'IPv6 only' => [['2606:4700::1111'], true];

        yield 'public IPv4 and IPv6' => [['93.184.216.34', '2606:4700::1111'], true];

        yield 'unresolvable' => [[], false];

        yield 'private IPv4' => [['10.0.0.8'], false];

        yield 'IPv6 loopback' => [['::1'], false];

        yield 'IPv6 unique local' => [['fd00::1'], false];

        yield 'IPv6 link-local' => [['fe80::1'], false];

        yield 'IPv4-mapped loopback' => [['::ffff:127.0.0.1'], false];

        yield 'public IPv4, then private IPv6' => [['93.184.216.34', 'fd00::1'], false];

        yield 'public IPv6, then private IPv4' => [['2606:4700::1111', '10.0.0.8'], false];
    }
}
