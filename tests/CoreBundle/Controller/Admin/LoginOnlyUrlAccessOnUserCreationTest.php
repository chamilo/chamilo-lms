<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Users log in through the login-only URL, so an account created on another URL cannot log in
 * until someone also gives it access there. registration.on_user_creation_automatically_add_access_to_login_only_url
 * does it at creation, from the admin user creation page and from the session admin
 * registration page (POST /api/access_urls/{id}/user). Off by default, nothing changes.
 */
final class LoginOnlyUrlAccessOnUserCreationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string SETTING = 'registration.on_user_creation_automatically_add_access_to_login_only_url';

    public function testUserCreatedFromTheAdminPageOnlyGetsTheCurrentUrlByDefault(): void
    {
        $loginUrl = $this->loginOnlyUrl();

        $userId = $this->createFromAdminPage('lourl_admin_off');

        $user = $this->reloadUser($userId);
        $this->assertTrue($this->getAccessUrl()->hasUser($user));
        $this->assertFalse($this->reloadUrl($loginUrl)->hasUser($user));
        $this->assertSame([], $user->getAuthSourcesAuthentications($this->reloadUrl($loginUrl)));
    }

    public function testUserCreatedFromTheAdminPageCanLogInOnTheLoginOnlyUrlWhenEnabled(): void
    {
        $loginUrl = $this->loginOnlyUrl();
        $this->enableSetting();

        $userId = $this->createFromAdminPage('lourl_admin_on');

        $user = $this->reloadUser($userId);
        $this->assertTrue($this->reloadUrl($this->getAccessUrl())->hasUser($user), 'The current URL is still given.');
        $this->assertTrue($this->reloadUrl($loginUrl)->hasUser($user));
        $this->assertSame(
            [UserAuthSource::PLATFORM],
            $user->getAuthSourcesAuthentications($this->reloadUrl($loginUrl)),
            'Logging in on the login-only URL needs an authentication method registered for it.'
        );
    }

    public function testUserCreatedFromTheSessionAdminRegistrationPageOnlyGetsItsUrlByDefault(): void
    {
        $loginUrl = $this->loginOnlyUrl();

        $user = $this->createFromRegistrationPage('lourl_api_off');

        $this->assertTrue($this->reloadUrl($this->getAccessUrl())->hasUser($user));
        $this->assertFalse($this->reloadUrl($loginUrl)->hasUser($user));
    }

    public function testUserCreatedFromTheSessionAdminRegistrationPageCanLogInOnTheLoginOnlyUrlWhenEnabled(): void
    {
        $loginUrl = $this->loginOnlyUrl();
        $this->enableSetting();

        $user = $this->createFromRegistrationPage('lourl_api_on');

        $this->assertTrue($this->reloadUrl($this->getAccessUrl())->hasUser($user));
        $this->assertTrue($this->reloadUrl($loginUrl)->hasUser($user));
        $this->assertSame([UserAuthSource::PLATFORM], $user->getAuthSourcesAuthentications($this->reloadUrl($loginUrl)));
    }

    private function loginOnlyUrl(): AccessUrl
    {
        $repository = self::getContainer()->get(AccessUrlRepository::class);
        $loginUrl = $repository->getOnlyLoginAccessUrl();

        if (null === $loginUrl) {
            $loginUrl = (new AccessUrl())
                ->setUrl('https://login-only-'.uniqid().'.example.org/')
                ->setActive(1)
                ->setIsLoginOnly(true)
                ->setCreator($this->getAdmin())
            ;
            $repository->create($loginUrl);
        }

        $this->assertNotSame($this->getAccessUrl()->getId(), $loginUrl->getId());

        return $loginUrl;
    }

    private function enableSetting(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting(self::SETTING, 'true');
    }

    private function createFromAdminPage(string $username): int
    {
        $client = self::createClient()->getKernelBrowser();
        $client->loginUser($this->getUser('admin'));
        $client->request('POST', '/admin/user-add-action', [
            'firstname' => 'Login',
            'lastname' => 'Only',
            'email' => $username.'@example.com',
            'username' => $username,
            'authSource' => [UserAuthSource::PLATFORM],
            'roles' => ['ROLE_STUDENT'],
            'locale' => 'en_US',
            'sendMail' => '0',
            'active' => '1',
            'passwordMode' => 'auto',
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseIsSuccessful();

        return (int) json_decode((string) $client->getResponse()->getContent(), true)['userId'];
    }

    private function createFromRegistrationPage(string $username): User
    {
        $sessionManager = $this->createUser('lourl_sm_'.$username, '', '', 'ROLE_SESSION_MANAGER');

        $this->createClientWithCredentials($this->getUserTokenFromUser($sessionManager))->request(
            'POST',
            '/api/access_urls/'.$this->getAccessUrl()->getId().'/user',
            ['json' => [
                'username' => $username,
                'email' => $username.'@example.com',
                'firstname' => 'Login',
                'lastname' => 'Only',
                'password' => 'Secret123!',
                'sendEmail' => false,
            ]]
        );
        $this->assertResponseStatusCodeSame(201);

        $user = $this->getEntityManager()->getRepository(User::class)->findOneBy(['username' => $username]);
        $this->assertInstanceOf(User::class, $user);

        return $this->reloadUser((int) $user->getId());
    }

    private function reloadUser(int $userId): User
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(User::class)->find($userId);
    }

    private function reloadUrl(AccessUrl $url): AccessUrl
    {
        return $this->getEntityManager()->getRepository(AccessUrl::class)->find($url->getId());
    }
}
