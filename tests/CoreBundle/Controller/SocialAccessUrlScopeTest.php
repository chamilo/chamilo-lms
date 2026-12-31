<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * ctrl-m-z-04: with several access URLs, the social tool and the public session "about" page
 * must never disclose the users or sessions of another tenant.
 */
final class SocialAccessUrlScopeTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSearchExcludesTheOtherUrlUserButKeepsTheSameUrlOne(): void
    {
        $client = self::createClient();
        $marker = 'sascope'.uniqid();
        $child = $this->createChildUrl();
        $otherUrlUser = $this->createUserOnUrl($marker.'_other', $child);
        $sameUrlMatch = $this->createUserOnUrl($marker.'_same', $this->getAccessUrl());
        $searcher = $this->createUserOnUrl($marker.'_searcher', $this->getAccessUrl());

        $client->loginUser($searcher);
        $client->request('GET', '/social-network/search?type=user&query='.$marker.'&number_of_items=1000');

        $this->assertResponseIsSuccessful();
        $ids = array_column(
            json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['results'],
            'id'
        );
        $this->assertContains($sameUrlMatch->getId(), $ids, 'A user of the current access URL must still be found.');
        $this->assertNotContains($otherUrlUser->getId(), $ids, 'A user of another access URL must never be disclosed.');
    }

    public function testUserProfileReturns404ForAUserOfAnotherAccessUrl(): void
    {
        $client = self::createClient();
        $child = $this->createChildUrl();
        $otherUrlUser = $this->createUserOnUrl('saprof_other_'.uniqid(), $child);
        $viewer = $this->createUserOnUrl('saprof_viewer_'.uniqid(), $this->getAccessUrl());

        $client->loginUser($viewer);
        $client->request('GET', '/social-network/user-profile/'.$otherUrlUser->getId());

        $this->assertResponseStatusCodeSame(404);
    }

    public function testUserProfileStillWorksForAUserOfTheCurrentAccessUrl(): void
    {
        $client = self::createClient();
        $target = $this->createUserOnUrl('saprof_same_'.uniqid(), $this->getAccessUrl());
        $viewer = $this->createUserOnUrl('saprof_viewer2_'.uniqid(), $this->getAccessUrl());

        $client->loginUser($viewer);
        $client->request('GET', '/social-network/user-profile/'.$target->getId());

        $this->assertResponseIsSuccessful();
    }

    public function testPersonalDataReturns403ForAnAdminWhenTheUserIsOnAnotherAccessUrl(): void
    {
        // The access URL scope is read through "current" via AccessUrlHelper::getCurrent(),
        // which always returns the root URL under the CLI SAPI PHPUnit runs under (see
        // SocialGroupJoinSecurityTest for the same limitation). An admin registered only on a
        // non-root URL is therefore never "active for the current URL" under test, which is
        // enough to exercise the access-URL scoping without simulating a Host switch.
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('privacy.disable_gdpr', 'false');
        $child = $this->createChildUrl();
        $otherUrlUser = $this->createUserOnUrl('sapd_other_'.uniqid(), $this->getAccessUrl());
        $admin = $this->createUserOnUrl('sapd_admin_'.uniqid(), $child, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request('GET', '/social-network/personal-data/'.$otherUrlUser->getId());

        $this->assertResponseStatusCodeSame(403);
    }

    public function testPersonalDataStillWorksForAnAdminOfTheSameAccessUrl(): void
    {
        // Both actor and target must be on the root URL here, since "current" always resolves
        // to it under test (see the comment above).
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('privacy.disable_gdpr', 'false');
        $root = $this->getAccessUrl();
        $target = $this->createUserOnUrl('sapd_same_'.uniqid(), $root);
        $admin = $this->createUserOnUrl('sapd_admin2_'.uniqid(), $root, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request('GET', '/social-network/personal-data/'.$target->getId());

        $this->assertResponseIsSuccessful();
    }

    public function testPersonalDataReturns403ForAnAdminWhenTheUserIsAlsoAnAdmin(): void
    {
        $client = self::createClient();
        $root = $this->getAccessUrl();
        $target = $this->createUserOnUrl('sapd_peer_'.uniqid(), $root, 'ROLE_ADMIN');
        $admin = $this->createUserOnUrl('sapd_admin3_'.uniqid(), $root, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request('GET', '/social-network/personal-data/'.$target->getId());

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeleteLegalReturns403ForAnAdminWhenTheUserIsAlsoOnAnotherAccessUrl(): void
    {
        $client = self::createClient([], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $root = $this->getAccessUrl();
        $child = $this->createChildUrl();
        $shared = $this->createUserOnUrl('sadl_shared_'.uniqid(), $root);
        $child->addUser($shared);
        self::getContainer()->get(AccessUrlRepository::class)->update($child);
        $admin = $this->createUserOnUrl('sadl_admin3_'.uniqid(), $root, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request(
            'POST',
            '/social-network/delete-legal',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['userId' => $shared->getId()], JSON_THROW_ON_ERROR)
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSendLegalTermReturns403ForAnAdminWhenTheUserIsOnAnotherAccessUrl(): void
    {
        // Without this header the CSRF check would answer the 403 of this test.
        $client = self::createClient([], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('privacy.disable_gdpr', 'false');
        $settings->updateSetting('registration.allow_terms_conditions', 'true');
        $child = $this->createChildUrl();
        $otherUrlUser = $this->createUserOnUrl('saslt_other_'.uniqid(), $this->getAccessUrl());
        $admin = $this->createUserOnUrl('saslt_admin_'.uniqid(), $child, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request(
            'POST',
            '/social-network/send-legal-term',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['userId' => $otherUrlUser->getId()], JSON_THROW_ON_ERROR)
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeleteLegalReturns403ForAnAdminWhenTheUserIsOnAnotherAccessUrl(): void
    {
        // Without this header the CSRF check would answer the 403 of this test.
        $client = self::createClient([], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::getContainer()->get(SettingsManager::class)->updateSetting('privacy.disable_gdpr', 'false');
        $child = $this->createChildUrl();
        $otherUrlUser = $this->createUserOnUrl('sadl_other_'.uniqid(), $this->getAccessUrl());
        $admin = $this->createUserOnUrl('sadl_admin_'.uniqid(), $child, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request(
            'POST',
            '/social-network/delete-legal',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['userId' => $otherUrlUser->getId()], JSON_THROW_ON_ERROR)
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSessionAboutReturns404ForASessionOfAnotherAccessUrl(): void
    {
        $client = self::createClient();
        $child = $this->createChildUrl();
        $session = (new Session())
            ->setTitle('sascope session other '.uniqid())
            ->addGeneralCoach($this->getAdmin())
            ->addAccessUrl($child)
        ;
        self::getContainer()->get(SessionRepository::class)->update($session);

        $client->request('GET', '/sessions/'.$session->getId().'/about');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testSessionAboutStillWorksForASessionOfTheCurrentAccessUrl(): void
    {
        $client = self::createClient();
        $session = $this->createSession('sascope session same '.uniqid());

        $client->request('GET', '/sessions/'.$session->getId().'/about');

        $this->assertResponseIsSuccessful();
    }

    private function createUserOnUrl(string $username, AccessUrl $url, string $role = ''): User
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);
        $admin = $this->getAdmin();

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($admin)
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;

        if ('' !== $role) {
            $user->addRole($role);
        }

        $repo->updateUser($user);

        return $user;
    }

    private function createChildUrl(): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);
        $child = (new AccessUrl())
            ->setUrl('https://social-access-url-scope-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        $urlRepo->create($child);

        return $child;
    }
}
