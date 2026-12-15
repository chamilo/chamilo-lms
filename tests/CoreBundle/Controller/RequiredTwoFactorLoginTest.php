<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Helpers\LogoutUrlHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TwoFactor\TotpSecretCipher;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;

use const JSON_THROW_ON_ERROR;

final class RequiredTwoFactorLoginTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testRequiredTeacherEnrolmentAndRecoveryCodeAreEnforced(): void
    {
        $client = self::createClient();
        $settings = self::getContainer()->get(SettingsManager::class);
        $oldEnabled = (string) $settings->getSetting('security.2fa_enable', true);
        $oldRoles = (string) $settings->getSetting('security.2fa_force_roles', true);

        try {
            $settings->updateSetting('security.2fa_enable', 'true');
            $settings->updateSetting('security.2fa_force_roles', '["TEACHER"]');
            $username = 'required_mfa_'.uniqid();
            $user = $this->createUser($username, role: 'ROLE_TEACHER');
            self::assertNotNull($user);
            $id = $user->getId();
            $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
            // Simulate Apache/PHP-FPM forwarding blank credential headers.
            $client->setServerParameter('HTTP_AUTHORIZATION', '');
            $client->setServerParameter('HTTP_X_CHAMILO_API_KEY', '');
            $client->jsonRequest('POST', '/api/authentication_token', ['username' => $username, 'password' => $username], $headers);
            self::assertResponseStatusCodeSame(401);
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username], $headers);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($data['requires2FAEnrolment']);
            self::assertSame('/account/2fa/setup', $data['redirect']);
            $client->request('GET', '/account/home');
            self::assertResponseRedirects('/account/2fa/setup', 303);
            $client->request('GET', '/check-session', [], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(403);
            self::assertResponseHeaderSame('X-Chamilo-Two-Factor-Blocked', '1');
            $client->request('GET', '/api/users/'.$id, [], [], ['HTTP_ACCEPT' => 'application/ld+json']);
            self::assertResponseStatusCodeSame(403);
            self::assertResponseHeaderSame('X-Chamilo-Two-Factor-Blocked', '1');
            $crawler = $client->request('GET', '/account/2fa/setup');
            self::assertResponseIsSuccessful();
            $secret = str_replace(' ', '', $crawler->filter('#manual-secret')->attr('value'));
            $csrf = $crawler->filter('input[name="_token"]')->attr('value');
            $client->request('POST', '/account/2fa/setup', ['code' => '123456', '_token' => 'invalid'], [], $headers);
            self::assertResponseStatusCodeSame(403);
            $totp = TOTP::create($secret, clock: new NativeClock());
            $code = $totp->now();
            $crawler = $client->request('POST', '/account/2fa/setup', ['code' => $code, '_token' => $csrf], [], $headers);
            self::assertResponseIsSuccessful();
            self::assertCount(10, $crawler->filter('ol li'));
            $recovery = $crawler->filter('ol li')->first()->text();
            $client->request('GET', '/account/home');
            self::assertResponseIsSuccessful();
            $client->request('GET', self::getContainer()->get(LogoutUrlHelper::class)->getPath(), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username, 'totp' => $code], $headers);
            self::assertResponseStatusCodeSame(401);
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username], $headers);
            self::assertResponseIsSuccessful();
            self::assertTrue(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['requires2FA']);
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username, 'totp' => $recovery], $headers);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/check-session', [], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $session = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($session['isAuthenticated']);
            self::assertSame($username, $session['user']['username']);
            $client->request('GET', self::getContainer()->get(LogoutUrlHelper::class)->getPath(), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username, 'totp' => $recovery], $headers);
            self::assertResponseStatusCodeSame(401);
            $reloaded = self::getContainer()->get(UserRepository::class)->find($id);
            self::assertCount(9, json_decode($reloaded->getMfaBackupCodes(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('security.2fa_force_roles', $oldRoles);
            $settings->updateSetting('security.2fa_enable', $oldEnabled);
        }
    }

    public function testRequiredTeacherTotpLoginPersistsAcrossRequests(): void
    {
        $client = self::createClient();
        $settings = self::getContainer()->get(SettingsManager::class);
        $oldEnabled = (string) $settings->getSetting('security.2fa_enable', true);
        $oldRoles = (string) $settings->getSetting('security.2fa_force_roles', true);

        try {
            $settings->updateSetting('security.2fa_enable', 'true');
            $settings->updateSetting('security.2fa_force_roles', '["TEACHER"]');
            $username = 'required_mfa_session_'.uniqid();
            $user = $this->createUser($username, role: 'ROLE_TEACHER');
            self::assertNotNull($user);
            $totp = TOTP::create(clock: new NativeClock());
            $secret = self::getContainer()->get(TotpSecretCipher::class)->encrypt($totp->getSecret());
            self::assertNotSame('', $secret);
            $user->setMfaEnabled(true)->setMfaService('TOTP')->setMfaSecret($secret);
            self::getContainer()->get(UserRepository::class)->updateUser($user);
            $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json'];
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username], $headers);
            self::assertResponseIsSuccessful();
            self::assertTrue(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['requires2FA']);
            $client->request('GET', '/check-session', [], [], $headers);
            self::assertResponseStatusCodeSame(401);
            $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username, 'totp' => $totp->now()], $headers);
            self::assertResponseIsSuccessful();
            $login = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($username, $login['username'] ?? null);
            $client->request('GET', '/check-session', [], [], $headers);
            self::assertResponseIsSuccessful();
            $session = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($session['isAuthenticated']);
            self::assertSame($username, $session['user']['username']);
            // Empty credentials must not turn an authenticated browser into a bearer client.
            $client->setServerParameter('HTTP_AUTHORIZATION', '');
            $client->setServerParameter('HTTP_X_CHAMILO_API_KEY', '');
            $client->request('GET', '/platform-config/list', [], [], $headers);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/check-session', [], [], $headers);
            self::assertResponseIsSuccessful();
            $session = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($session['isAuthenticated']);
            self::assertSame($username, $session['user']['username']);
            $client->request('GET', self::getContainer()->get(LogoutUrlHelper::class)->getPath(), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            $client->request('GET', '/check-session', [], [], $headers);
            self::assertResponseStatusCodeSame(401);
        } finally {
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('security.2fa_force_roles', $oldRoles);
            $settings->updateSetting('security.2fa_enable', $oldEnabled);
        }
    }
}
