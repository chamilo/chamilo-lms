<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class TemporaryPasswordLoginTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTemporaryPasswordRedirectAndServerSideRestrictions(): void
    {
        $client = self::createClient();
        // A forwarded empty Authorization header is not an API credential.
        $client->setServerParameter('HTTP_AUTHORIZATION', '');
        $client->setServerParameter('HTTP_X_CHAMILO_API_KEY', '');
        $username = 'temporary_valid_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $id = $user->getId();
        $user->markTemporaryPassword(new DateTime('+1 day'));
        self::getContainer()->get(UserRepository::class)->updateUser($user);

        $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($body['temporary_password']);
        self::assertSame('/account/change-password', $body['redirect']);

        $client->request('GET', '/account/home');
        self::assertResponseRedirects('/account/change-password', 303);
        $client->request('GET', '/api/users/'.$id, [], [], ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/account/change-password');
        self::assertResponseIsSuccessful();

        // Theme resources and public bootstrap must work without unlocking the platform.
        $client->request('GET', '/themes/chamilo/colors.css');
        self::assertResponseIsSuccessful();
        // BrowserKit captures the body emitted by the streamed theme response.
        self::assertStringContainsString('--color-primary-base', $client->getInternalResponse()->getContent());
        $client->request('GET', '/platform-config/list');
        self::assertResponseIsSuccessful();
        $configuration = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('visual_theme', $configuration);
        self::assertArrayHasKey('security.allow_captcha', $configuration['settings']);
        self::assertArrayNotHasKey('security.mcp_access_allowed', $configuration['settings']);
        self::assertArrayNotHasKey('bbb', $configuration['plugins']);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $client->request('GET', '/themes/chamilo/palette', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('X-Chamilo-Temporary-Password-Blocked', '1');
        $client->request('GET', '/platform-config/list/course_settings', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('X-Chamilo-Temporary-Password-Blocked', '1');
        $client->request('GET', '/account/home');
        self::assertResponseRedirects('/account/change-password', 303);
    }

    public function testExpiredTemporaryPasswordCannotAuthenticate(): void
    {
        $client = self::createClient();
        $username = 'temporary_expired_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $user->markTemporaryPassword(new DateTime('-1 hour'));
        self::getContainer()->get(UserRepository::class)->updateUser($user);
        $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testTemporaryPasswordCannotIssueApiToken(): void
    {
        $client = self::createClient();
        $username = 'temporary_api_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $user->markTemporaryPassword(null);
        self::getContainer()->get(UserRepository::class)->updateUser($user);
        $client->jsonRequest('POST', '/api/authentication_token', ['username' => $username, 'password' => $username]);
        self::assertResponseStatusCodeSame(401);
    }
}
