<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Statistics;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The duplicate users report and its account actions stay inside the access URL of the request.
 */
final class StatisticsAccessUrlScopeTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/statistics/index.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        parent::tearDown();
    }

    public function testAPlainAdminDoesNotReachTheAccountsOfAnotherUrl(): void
    {
        $here = $this->getAccessUrl();
        $other = (new AccessUrl())
            ->setUrl('https://stats-scope-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($other);

        $admin = $this->userOnUrl('stats_scope_admin', $here, 'ROLE_ADMIN');
        $local = $this->userOnUrl('stats_scope_twin_a', $here);
        $localTwin = $this->userOnUrl('stats_scope_twin_b', $here);
        $foreign = $this->userOnUrl('stats_scope_twin_c', $other);
        foreach ([$local, $localTwin, $foreign] as $user) {
            $user->setFirstname('StatsScope')->setLastname('Twin');
        }
        $this->getEntityManager()->flush();

        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        ChamiloSession::write('_user', ['id' => $admin->getId(), 'user_id' => $admin->getId()]);

        $this->assertTrue(Statistics::canChangeAccount((int) $local->getId()));
        $this->assertFalse(Statistics::canChangeAccount((int) $foreign->getId()));
        $this->assertEqualsCanonicalizing(
            [(int) $local->getId(), (int) $localTwin->getId()],
            Statistics::getDuplicateUserGroupUserIds('name', (int) $local->getId())
        );
        $this->assertSame([], Statistics::getDuplicateUserGroupUserIds('name', (int) $foreign->getId()));
    }

    private function userOnUrl(string $username, AccessUrl $url, string $role = ''): User
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;
        if ('' !== $role) {
            $user->addRole($role);
        }
        $repo->updateUser($user);

        return $user;
    }
}
