<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * api_get_platform_default_isocode(): the isocode of the platform language, from the setting or from the
 * english name stored by older configurations.
 */
final class W2bApiLibIsocodeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
        $this->getEntityManager()->clear();
    }

    /**
     * Makes api_get_setting() answer the given values (and an empty string for anything else), so the legacy
     * fallback on the english name, only reached when both settings disagree, can be exercised.
     *
     * @param array<string, string> $values
     */
    private function stubSettings(array $values): void
    {
        $realContainer = self::getContainer();
        $settings = $this->createMock(SettingsManager::class);
        $settings->method('getSetting')->willReturnCallback(static fn (string $name) => $values[$name] ?? '');

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id) => SettingsManager::class === $id ? $settings : $realContainer->get($id)
        );
        $container->method('has')->willReturnCallback(static fn (string $id) => $realContainer->has($id));
        Container::setContainer($container);
    }

    protected function tearDown(): void
    {
        Container::setContainer(self::getContainer());
        parent::tearDown();
    }

    private function language(string $englishName, string $isocode): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO language (original_name, english_name, isocode, available) VALUES (?, ?, ?, 1)',
            ['Orig '.$englishName, $englishName, $isocode]
        );
    }

    public function testTheIsocodeSettingWins(): void
    {
        $this->stubSettings(['language.platform_language' => ' es_ES ', 'platformLanguage' => 'French']);

        $this->assertSame('es_ES', api_get_platform_default_isocode());
    }

    public function testNoSettingGivesNull(): void
    {
        $this->stubSettings([]);

        $this->assertNull(api_get_platform_default_isocode());
    }

    public function testTheEnglishNameFallbackReturnsTheMatchingIsocode(): void
    {
        $this->language('W2bTestLang', 'zz_ZB');
        $this->stubSettings(['platformLanguage' => 'W2bTestLang']);

        $this->assertSame('zz_ZB', api_get_platform_default_isocode());
    }

    public function testTheEnglishNameFallbackIsTrimmedAndExact(): void
    {
        $this->language('W2bTestLang', 'zz_ZB');
        $this->stubSettings(['platformLanguage' => "  W2bTestLang \t"]);
        $this->assertSame('zz_ZB', api_get_platform_default_isocode());

        $this->stubSettings(['platformLanguage' => 'W2bTestLan']);
        $this->assertNull(api_get_platform_default_isocode());
    }

    public function testTheEnglishNameFallbackDoesNotMatchTheOriginalName(): void
    {
        $this->language('W2bTestLang', 'zz_ZB');
        $this->stubSettings(['platformLanguage' => 'Orig W2bTestLang']);

        $this->assertNull(api_get_platform_default_isocode());
    }

    public function testTheEnglishNameFallbackIgnoresCase(): void
    {
        $this->language('W2bTestLang', 'zz_ZB');
        $this->stubSettings(['platformLanguage' => 'w2btestlang']);

        $this->assertSame('zz_ZB', api_get_platform_default_isocode());
    }

    public function testTheEnglishNameFallbackTreatsQuotesAndWildcardsLiterally(): void
    {
        $this->language("W2b'Lang", 'zz_ZC');
        $this->stubSettings(['platformLanguage' => "W2b'Lang"]);
        $this->assertSame('zz_ZC', api_get_platform_default_isocode());

        $this->stubSettings(['platformLanguage' => "x' OR '1'='1"]);
        $this->assertNull(api_get_platform_default_isocode());

        $this->stubSettings(['platformLanguage' => 'W2b%']);
        $this->assertNull(api_get_platform_default_isocode());
    }
}
