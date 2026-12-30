<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use ImsLtiCartridge;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * ImsLtiCartridge::resolveLaunchUrl() fetches a teacher-set cartridge URL (SSRF-safe, via
 * SafeHttpClientHelper) and used to return its blti:launch_url element VERBATIM, with no check
 * on the parsed value itself. That value overwrites the tool's launch_url (legacy
 * ImsLtiPlugin::getLaunchUrlFromCartridge() and ExternalToolType::onPostSubmit()) AFTER the
 * launch_url field's own Url() form constraint already ran - so a cartridge whose XML carries a
 * non-http(s) launch_url (javascript:, file://, ...) bypassed that constraint entirely.
 * extractLaunchUrlFromCartridgeXml() is the parse step, split out of resolveLaunchUrl() so it can
 * be exercised directly against fixture XML without a real network fetch.
 */
final class ImsLtiCartridgeLaunchUrlSchemeTest extends KernelTestCase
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

        require_once api_get_path(SYS_PLUGIN_PATH).'ImsLti/ImsLtiCartridge.php';
    }

    private function cartridgeXml(string $launchUrl): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<cartridge_basiclti_link xmlns:blti="http://www.imsglobal.org/xsd/imslticc_v1p0">'
            .'<blti:launch_url>'.$launchUrl.'</blti:launch_url>'
            .'</cartridge_basiclti_link>';
    }

    public function testAnHttpLaunchUrlIsReturned(): void
    {
        $xml = $this->cartridgeXml('https://tool.example.com/launch');

        $this->assertSame(
            'https://tool.example.com/launch',
            ImsLtiCartridge::extractLaunchUrlFromCartridgeXml($xml)
        );
    }

    #[DataProvider('provideUnsafeLaunchUrls')]
    public function testANonHttpLaunchUrlIsRejected(string $launchUrl): void
    {
        $xml = $this->cartridgeXml($launchUrl);

        $this->assertNull(ImsLtiCartridge::extractLaunchUrlFromCartridgeXml($xml));
    }

    public static function provideUnsafeLaunchUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];

        yield 'file' => ['file:///etc/passwd'];

        yield 'no scheme' => ['not-a-url'];

        yield 'html breakout despite http scheme' => ['http://evil.example.com/"><script>alert(1)</script>'];
    }

    public function testEmptyContentIsRejected(): void
    {
        $this->assertNull(ImsLtiCartridge::extractLaunchUrlFromCartridgeXml(''));
    }

    public function testInvalidXmlIsRejected(): void
    {
        $this->assertNull(ImsLtiCartridge::extractLaunchUrlFromCartridgeXml('not xml at all <<<'));
    }

    public function testXmlWithNoLaunchUrlElementIsRejected(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<cartridge_basiclti_link xmlns:blti="http://www.imsglobal.org/xsd/imslticc_v1p0">'
            .'</cartridge_basiclti_link>';

        $this->assertNull(ImsLtiCartridge::extractLaunchUrlFromCartridgeXml($xml));
    }
}
