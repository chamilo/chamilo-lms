<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use ImsLtiPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * jwks_url is fetched server-side (ImsLtiPlugin::getToolPublicKey()); the fetch itself is already
 * SSRF-safe (SafeHttpClientHelper). launch_url, login_url and redirect_url are never fetched
 * server-side, but are echoed back into a <form action> at launch time (form.php, login.php,
 * auth.php). All four used to be validated only as FILTER_VALIDATE_URL-equivalent syntax, which
 * happily accepts "file:///etc/passwd" or any other scheme. ImsLtiPlugin::isHttpUrl() is the guard
 * configure.php now runs on all four fields, in both the add and edit branches, before persisting.
 *
 * Beyond the scheme, isHttpUrl() also rejects a syntactically "valid" http(s) URL that carries
 * characters which would break out of an HTML attribute if ever echoed without re-escaping
 * (quotes, angle brackets, whitespace, control characters) - a value with one of those passes
 * FILTER_VALIDATE_URL on its own, so it is checked separately.
 */
final class ImsLtiUrlSchemeTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/ImsLti/configure.php');
        $request->setSession($session);
        $request->setLocale('en_US');
        Container::setRequest($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'ImsLti/ImsLtiPlugin.php';
    }

    #[DataProvider('provideSafeUrls')]
    public function testHttpAndHttpsUrlsAreAccepted(string $url): void
    {
        $this->assertTrue(ImsLtiPlugin::isHttpUrl($url));
    }

    public static function provideSafeUrls(): iterable
    {
        yield 'https' => ['https://issuer.example.com/.well-known/jwks.json'];

        yield 'http' => ['http://issuer.example.com/jwks.json'];
    }

    #[DataProvider('provideUnsafeUrls')]
    public function testOtherSchemesAreRejected(string $url): void
    {
        $this->assertFalse(ImsLtiPlugin::isHttpUrl($url));
    }

    public static function provideUnsafeUrls(): iterable
    {
        yield 'file' => ['file:///etc/passwd'];

        yield 'ftp' => ['ftp://internal.example.com/jwks.json'];

        yield 'gopher' => ['gopher://127.0.0.1:6379/_FLUSHALL'];

        yield 'javascript' => ['javascript:alert(1)'];

        yield 'no scheme at all' => ['not-a-url'];

        yield 'protocol-relative' => ['//internal.example.com/jwks.json'];
    }

    #[DataProvider('provideHtmlBreakoutUrls')]
    public function testAnHttpUrlCarryingHtmlBreakoutCharactersIsRejected(string $url): void
    {
        $this->assertFalse(ImsLtiPlugin::isHttpUrl($url));
    }

    public static function provideHtmlBreakoutUrls(): iterable
    {
        yield 'double quote + tag' => ['http://evil.example.com/"><script>alert(1)</script>'];

        yield 'single quote' => ["http://evil.example.com/'onmouseover='alert(1)"];

        yield 'angle bracket' => ['http://evil.example.com/<svg onload=alert(1)>'];

        yield 'raw space' => ['http://evil.example.com/ onmouseover=alert(1)'];

        yield 'no host' => ['http:///path-only'];
    }
}
