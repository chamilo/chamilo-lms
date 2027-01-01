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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The auth-sources actions act on the accounts of one access URL: an admin must not reach those of another.
 */
class AccessUrlControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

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

        // setCurrentUrl() only updates the user's side of the relation in memory; refresh $url so
        // its own users collection (AccessUrl::hasUser()) reflects the row just flushed -- needed
        // because the very first request in a test reuses this same, already-booted container
        // (KernelBrowser only reboots from the second request on).
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->refresh($url);

        return $user;
    }

    private function createChildUrl(): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);
        $admin = $this->getAdmin();
        $child = (new AccessUrl())
            ->setUrl('https://access-url-controller-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($admin)
        ;
        $urlRepo->create($child);

        return $child;
    }

    /**
     * Like createChildUrl(), but stored as a plain http:// URL at a given host, so a test request
     * sent with that same HTTP_HOST resolves AccessUrlHelper::getCurrent() to it -- needed to
     * reproduce the real attack, where the request physically arrives through the attacker's own
     * sub-portal host.
     */
    private function hasAuthSource(User $user, AccessUrl $url, string $authentication): bool
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $count = (int) $em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(UserAuthSource::class, 'a')
            ->where('a.user = :user')
            ->andWhere('a.url = :url')
            ->andWhere('a.authentication = :auth')
            ->setParameter('user', $user->getId())
            ->setParameter('url', $url->getId())
            ->setParameter('auth', $authentication)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    public function testAdminCannotReadOrChangeTheAuthSourcesOfAnotherAccessUrl(): void
    {
        $client = static::createClient();
        $admin = $this->createUserOnUrl('auc_admin', $this->getAccessUrl(), 'ROLE_ADMIN');
        $otherUrl = $this->createChildUrl();
        $target = $this->createUserOnUrl('auc_target', $otherUrl);

        $client->loginUser($admin);
        $client->request('GET', '/access-url/auth-sources/list?access_url=/api/access_urls/'.$otherUrl->getId());
        $this->assertResponseStatusCodeSame(403);

        $client->request('POST', '/access-url/auth-sources/assign', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], json_encode([
            'access_url' => '/api/access_urls/'.$otherUrl->getId(),
            'auth_source' => UserAuthSource::PLATFORM,
            'users' => ['/api/users/'.$target->getId()],
        ]));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminCannotAssignAuthSourcesToAUserOfAnotherAccessUrl(): void
    {
        $client = static::createClient();
        $root = $this->getAccessUrl();
        $admin = $this->createUserOnUrl('auc_admin2', $root, 'ROLE_ADMIN');
        $target = $this->createUserOnUrl('auc_target2', $this->createChildUrl());

        $client->loginUser($admin);
        $client->request('POST', '/access-url/auth-sources/assign', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], json_encode([
            'access_url' => '/api/access_urls/'.$root->getId(),
            'auth_source' => UserAuthSource::PLATFORM,
            'users' => ['/api/users/'.$target->getId()],
        ]));
        $this->assertResponseStatusCodeSame(403);
        self::assertFalse($this->hasAuthSource($target, $root, UserAuthSource::PLATFORM));
    }
}
