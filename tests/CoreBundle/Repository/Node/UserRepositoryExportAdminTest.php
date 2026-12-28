<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The course export pre-fills an "admin" identity. Course teachers reach it, so only a platform admin may
 * receive the username and email of an administrator.
 */
final class UserRepositoryExportAdminTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/');
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        Container::setSession($session);
        Container::setRequest($request);
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        parent::tearDown();
    }

    public function testAnAdministratorReceivesTheDefaultAdministrator(): void
    {
        $repository = self::getContainer()->get(UserRepository::class);
        $this->logInAs($this->getUser('admin'));

        $expected = $repository->findOnePlatformAdmin();
        $this->assertSame($expected->getUsername(), $repository->getDefaultAdminForExport()['username']);
    }

    public function testATeacherReceivesTheirOwnIdentityOnly(): void
    {
        $teacher = $this->createUser('export_teacher', 'export_teacher', 'export_teacher@example.org');
        $this->logInAs($teacher);

        $this->assertSame(
            ['id' => (string) $teacher->getId(), 'username' => 'export_teacher', 'email' => 'export_teacher@example.org'],
            self::getContainer()->get(UserRepository::class)->getDefaultAdminForExport()
        );
    }

    private function logInAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_user', ['id' => $user->getId()]);
    }
}
