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
 * getToolPublicKey() fetches a teacher-set JWKS URL server-side. The fetch itself is already
 * SSRF-safe (SafeHttpClientHelper), but the save-time validation used to be plain
 * FILTER_VALIDATE_URL-equivalent syntax checking, which happily accepts "file:///etc/passwd" or
 * any other scheme - ImsLtiPlugin::isSafeJwksUrlScheme() is the guard configure.php now runs
 * before persisting the value, so a bad scheme is rejected with feedback instead of silently
 * stored (and always failing the later fetch).
 */
final class ImsLtiJwksUrlSchemeTest extends KernelTestCase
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
        $this->assertTrue(ImsLtiPlugin::isSafeJwksUrlScheme($url));
    }

    public static function provideSafeUrls(): iterable
    {
        yield 'https' => ['https://issuer.example.com/.well-known/jwks.json'];

        yield 'http' => ['http://issuer.example.com/jwks.json'];
    }

    #[DataProvider('provideUnsafeUrls')]
    public function testOtherSchemesAreRejected(string $url): void
    {
        $this->assertFalse(ImsLtiPlugin::isSafeJwksUrlScheme($url));
    }

    public static function provideUnsafeUrls(): iterable
    {
        yield 'file' => ['file:///etc/passwd'];

        yield 'ftp' => ['ftp://internal.example.com/jwks.json'];

        yield 'gopher' => ['gopher://127.0.0.1:6379/_FLUSHALL'];

        yield 'no scheme at all' => ['not-a-url'];

        yield 'protocol-relative' => ['//internal.example.com/jwks.json'];
    }
}
