<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The headers of the security settings are shown to the administrator as active, so they must reach
 * the browser, and only the value the administrator chose.
 */
class SecurityHeadersSubscriberTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testConfiguredHeadersAreSent(): void
    {
        $client = self::createClient();
        $this->set('security_x_frame_options', 'SAMEORIGIN');
        $this->set('security_x_content_type_options', 'nosniff');
        $this->set('security_referrer_policy', 'same-origin');

        $client->request('GET', '/login');

        self::assertResponseHeaderSame('X-Frame-Options', 'SAMEORIGIN');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
    }

    public function testEmptiedSettingSendsNoHeader(): void
    {
        $client = self::createClient();
        $this->set('security_x_frame_options', '');

        $client->request('GET', '/login');

        self::assertResponseNotHasHeader('X-Frame-Options');
    }

    public function testStrictTransportSecurityIsSentOverHttpsOnly(): void
    {
        $client = self::createClient();
        $this->set('security_strict_transport', 'strict-transport-security: max-age=31536000; includeSubDomains');

        $client->request('GET', '/login');
        self::assertResponseNotHasHeader('Strict-Transport-Security');

        $client->request('GET', '/login', [], [], ['HTTPS' => 'on']);
        self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=31536000');
    }

    public function testChosenStrictTransportSecurityValueIsKept(): void
    {
        $client = self::createClient();
        $this->set('security_strict_transport', 'max-age=600; includeSubDomains');

        $client->request('GET', '/login', [], [], ['HTTPS' => 'on']);

        self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=600; includeSubDomains');
    }

    private function set(string $variable, string $value): void
    {
        static::getContainer()->get(SettingsManager::class)->updateSetting('security.'.$variable, $value);
    }
}
