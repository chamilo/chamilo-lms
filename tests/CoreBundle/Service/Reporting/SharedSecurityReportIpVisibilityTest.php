<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\SettingsManagerHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Reporting\SharedSecurityReportIpVisibility;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sylius\Bundle\SettingsBundle\Model\Settings;
use Sylius\Bundle\SettingsBundle\Model\SettingsInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RequestStack;

final class SharedSecurityReportIpVisibilityTest extends TestCase
{
    public function testEveryPortalMustExplicitlyAllowIpVisibility(): void
    {
        $first = (new AccessUrl())->setUrl('https://first.example.test/');
        $second = (new AccessUrl())->setUrl('https://second.example.test/');
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($first, 1);
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($second, 2);
        $urls = $this->createStub(AccessUrlRepository::class);
        $urls->method('findAll')->willReturn([$first, $second]);
        $settings = new class extends SettingsManager {
            public function __construct() {}

            public function load(string $schemaAlias, ?string $namespace = null, bool $ignoreUnknown = true): SettingsInterface
            {
                $settings = new Settings();
                $settings->setParameters(['hide_ip_address' => 1 === $this->getUrl()?->getId() ? 'false' : 'true']);

                return $settings;
            }
        };
        $settings->setUrl($first);
        $access = new AccessUrlHelper($urls, new RequestStack());
        $overrides = new SettingsManagerHelper(new ParameterBag(), $access);
        self::assertTrue((new SharedSecurityReportIpVisibility($settings, $urls, $overrides))->isHidden());
        self::assertSame($first, $settings->getUrl());
        $overrides = new SettingsManagerHelper(new ParameterBag(['settings_overrides' => [2 => ['tracking.hide_ip_address' => 'false']]]), $access);
        self::assertFalse((new SharedSecurityReportIpVisibility($settings, $urls, $overrides))->isHidden());
        self::assertSame($first, $settings->getUrl());
        $overrides = new SettingsManagerHelper(new ParameterBag(['settings_overrides' => [1 => ['tracking.hide_ip_address' => 'true'], 2 => ['tracking.hide_ip_address' => 'false']]]), $access);
        self::assertTrue((new SharedSecurityReportIpVisibility($settings, $urls, $overrides))->isHidden());
    }
}
