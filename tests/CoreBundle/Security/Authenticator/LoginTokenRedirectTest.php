<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authenticator;

use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * A user who logs in on the login-only URL is sent to their portal with a login token. The portal
 * answers with its own after-login page, so the per-profile redirection applies there too, as when
 * logging in on that portal directly.
 */
final class LoginTokenRedirectTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTokenCheckSendsTheProfileDestination(): void
    {
        $client = self::createClient();
        $this->setSetting('registration.redirect_after_login', '{"STUDENT":"sessions"}');
        $this->setSetting('workflows.go_to_course_after_login', 'false');
        $user = $this->createUser('login_token_redirect', role: 'ROLE_STUDENT');

        $data = $this->checkToken($client, self::getContainer()->get(JWTTokenManagerInterface::class)->create($user));

        self::assertSame('/sessions', $data['afterLogin']);
    }

    public function testTokenCheckNeverSendsAnExternalDestination(): void
    {
        $client = self::createClient();
        $this->setSetting('registration.redirect_after_login', '{"STUDENT":"//example.invalid/"}');
        $this->setSetting('workflows.go_to_course_after_login', 'false');
        $user = $this->createUser('login_token_redirect_unsafe', role: 'ROLE_STUDENT');

        $data = $this->checkToken($client, self::getContainer()->get(JWTTokenManagerInterface::class)->create($user));

        self::assertSame('/home', $data['afterLogin']);
    }

    private function checkToken(KernelBrowser $client, string $token): array
    {
        $client->request('POST', '/login/token/check', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }
}
