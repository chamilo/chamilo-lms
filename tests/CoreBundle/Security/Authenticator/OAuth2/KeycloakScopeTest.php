<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\OAuth2;

use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use const PHP_URL_QUERY;

final class KeycloakScopeTest extends KernelTestCase
{
    /**
     * Recent Keycloak versions refuse the user details to a login without the "openid" scope, and
     * the library requests it only for a known version: the platform must give one by default.
     */
    public function testOpenidIsRequestedWithoutAConfiguredVersion(): void
    {
        $provider = self::getContainer()->get(ClientRegistry::class)->getClient('keycloak')->getOAuth2Provider();

        parse_str((string) parse_url($provider->getAuthorizationUrl(), PHP_URL_QUERY), $query);

        self::assertContains('openid', explode(' ', (string) $query['scope']));
    }
}
