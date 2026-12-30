<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * With several access URLs, the search of the social network must never disclose the users of another one.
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

    private function createUserOnUrl(string $username, AccessUrl $url): User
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
