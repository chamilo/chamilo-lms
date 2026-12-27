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
        // A plain ROLE_ADMIN registered on the root access URL is unrestricted
        // (AccessUrlScopeHelper::isUnrestricted()), so the admin here must be registered on a
        // non-root URL instead, to actually exercise the per-URL scoping this finding is about.
        $client = self::createClient();
        $child = $this->createChildUrl();
        $otherUrlUser = $this->createUserOnUrl('sapd_other_'.uniqid(), $this->getAccessUrl());
        $admin = $this->createUserOnUrl('sapd_admin_'.uniqid(), $child, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request('GET', '/social-network/personal-data/'.$otherUrlUser->getId());

        $this->assertResponseStatusCodeSame(403);
    }

    public function testPersonalDataStillWorksForAnAdminOfTheSameAccessUrl(): void
    {
        $client = self::createClient();
        $child = $this->createChildUrl();
        $target = $this->createUserOnUrl('sapd_same_'.uniqid(), $child);
        $admin = $this->createUserOnUrl('sapd_admin2_'.uniqid(), $child, 'ROLE_ADMIN');

        $client->loginUser($admin);
        $client->request('GET', '/social-network/personal-data/'.$target->getId());

        $this->assertResponseIsSuccessful();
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
