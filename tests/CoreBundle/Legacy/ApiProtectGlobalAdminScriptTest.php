<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * legacy-admin-06/07: update_schema.php (arbitrary schema-altering DDL, including DROP COLUMN, on the whole
 * platform) and access_url_check_user_session.php (attaching any user of any access URL to the current one) used
 * to gate on api_protect_admin_script(true), which also admits SESSION admins. Both now call
 * api_protect_global_admin_script() instead, which must deny a session admin and allow only a real global admin.
 */
final class ApiProtectGlobalAdminScriptTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        self::getContainer()->get('security.token_storage')->setToken(null);
        parent::tearDown();
    }

    private function loginAs(User $user): void
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        self::getContainer()->get('security.token_storage')->setToken($token);
        ChamiloSession::write('_user', ['id' => $user->getId()]);
    }

    public function testSessionAdminIsDenied(): void
    {
        $sessionAdmin = $this->createUser('p06_session_admin', '', '', 'ROLE_SESSION_MANAGER');
        $this->loginAs($sessionAdmin);

        $this->expectException(NotAllowedException::class);
        api_protect_global_admin_script();
    }

    public function testHrmIsDenied(): void
    {
        $hrm = $this->createUser('p06_hrm', '', '', 'ROLE_HR');
        $this->loginAs($hrm);

        $this->expectException(NotAllowedException::class);
        api_protect_global_admin_script();
    }

    public function testGlobalAdminIsAllowed(): void
    {
        $this->loginAs($this->getUser('admin'));

        self::assertTrue(api_protect_global_admin_script());
    }
}
