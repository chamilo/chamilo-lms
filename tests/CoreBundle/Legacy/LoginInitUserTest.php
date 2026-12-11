<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Login;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Login::init_user() fills the legacy session of a user that just authenticated (used by the OnlyOffice callback).
 * Its SQL used the pre-2.0 user.user_id column and failed on any database; written on the DBAL version.
 */
final class LoginInitUserTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/Onlyoffice/callback.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function authenticate(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_user', ['user_id' => $user->getId(), 'status' => $user->getStatus(), 'uidReset' => true]);
    }

    public function testTheLegacySessionIsFilledWithTheDataOfTheUser(): void
    {
        $user = $this->createUser('li_init', 'Ada', 'Lovelace', 'ROLE_TEACHER');
        $conn = self::getContainer()->get('doctrine')->getConnection();
        $conn->insert('track_e_login', ['login_user_id' => $user->getId(), 'login_date' => '2020-01-01 10:00:00', 'user_ip' => '10.0.0.1', 'access_url_id' => 1]);
        $conn->insert('track_e_login', ['login_user_id' => $user->getId(), 'login_date' => '2021-02-03 04:05:06', 'user_ip' => '10.0.0.1', 'access_url_id' => 1]);
        $this->authenticate($user);

        Login::init_user($user->getId(), true);

        $sessionUser = ChamiloSession::read('_user');
        $this->assertSame($user->getId(), $sessionUser['user_id']);
        $this->assertSame($user->getFirstname(), $sessionUser['firstName']);
        $this->assertSame($user->getLastname(), $sessionUser['lastName']);
        $this->assertSame(1, (int) $sessionUser['status']);
        $this->assertFalse(ChamiloSession::read('is_platformAdmin'));
    }

    public function testAUserWithoutAnyLoginIsStillInitialised(): void
    {
        $user = $this->createUser('li_nologin', 'Bob', 'Builder');
        $this->authenticate($user);

        Login::init_user($user->getId(), true);

        $this->assertSame($user->getFirstname(), ChamiloSession::read('_user')['firstName']);
    }

    public function testAnAdministratorIsFlaggedAsPlatformAdmin(): void
    {
        $admin = $this->createUser('li_admin', 'Root', 'Admin', 'ROLE_ADMIN');
        $this->authenticate($admin);

        Login::init_user($admin->getId(), true);

        $this->assertTrue(ChamiloSession::read('is_platformAdmin'));
    }
}
