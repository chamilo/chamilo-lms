<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SocialManager;

/**
 * The server fetches the link of a social post, so an address of the internal network must be refused, however
 * it is written. Only literal addresses are tested: a host name would need a real DNS query.
 */
final class SocialManagerUrlSafetyTest extends TestCase
{
    #[DataProvider('urlProvider')]
    public function testOnlyPublicAddressesAreSafe(string $url, bool $expected): void
    {
        $this->assertSame($expected, SocialManager::isUrlSafe($url));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function urlProvider(): iterable
    {
        yield 'public IPv4' => ['https://93.184.216.34/', true];

        yield 'public IPv6' => ['https://[2606:4700::1111]/', true];

        yield 'public IPv6 with a port' => ['https://[2606:4700::1111]:8443/page', true];

        yield 'private IPv4' => ['http://10.0.0.8/', false];

        yield 'IPv4 loopback' => ['http://127.0.0.1/', false];

        yield 'IPv6 loopback' => ['http://[::1]/', false];

        yield 'IPv4-mapped loopback' => ['http://[::ffff:127.0.0.1]/', false];

        yield 'IPv6 unique local' => ['http://[fd00::1]/', false];

        yield 'IPv6 link-local' => ['http://[fe80::1]/', false];

        yield 'other scheme' => ['ftp://[2606:4700::1111]/', false];
    }
}
