<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\Ldap;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Security\LdapUser;

final class LdapAdministrativeImportTest extends TestCase
{
    public function testAdministrativeCreationUsesRandomPasswordAndLdapSource(): void
    {
        $portal = $this->portal(1);
        $authenticator = $this->authenticator($portal, null, true);
        $user = $authenticator->createUser($this->directoryUser(), false, 0);
        self::assertTrue($portal->hasUser($user));
        self::assertTrue($user->isStudent());
        self::assertNotNull($user->getAuthSourceByAuthentication(UserAuthSource::LDAP, $portal));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', (string) $user->getPlainPassword());
    }

    public function testAdministrativeRefreshDoesNotReplaceTheLocalPassword(): void
    {
        $portal = $this->portal(1);
        $user = $this->existingUser($portal);
        $authenticator = $this->authenticator($portal, $user, true);
        self::assertSame($user, $authenticator->createUser($this->directoryUser(), false, 5));
        self::assertSame('Directory', $user->getFirstname());
        self::assertSame('existing-password-hash', $user->getPassword());
        self::assertNull($user->getPlainPassword());
    }

    public function testLocalAccountCannotBeTakenOverByAnAdministrativeImport(): void
    {
        $portal = $this->portal(1);
        $user = $this->existingUser($portal, false);
        $authenticator = $this->authenticator($portal, $user, false);
        $this->expectException(InvalidArgumentException::class);
        $authenticator->createUser($this->directoryUser(), false, 5);
    }

    public function testSharedAccountCannotBeRefreshedFromOnePortal(): void
    {
        $portal = $this->portal(1);
        $user = $this->existingUser($portal)->setCurrentUrl($this->portal(2));
        $authenticator = $this->authenticator($portal, $user, false);
        $this->expectException(InvalidArgumentException::class);
        $authenticator->createUser($this->directoryUser(), false, 5);
    }

    public function testDirectoryMappingCannotCreateAnAdministrator(): void
    {
        $authenticator = $this->authenticator($this->portal(1), null, false);
        $this->expectException(InvalidArgumentException::class);
        $authenticator->createUser($this->directoryUser('ROLE_ADMIN'), false, 0);
    }

    public function testExistingAccountCannotBeSilentlyReusedWhenCreationWasExpected(): void
    {
        $portal = $this->portal(1);
        $authenticator = $this->authenticator($portal, $this->existingUser($portal), false);
        $this->expectException(InvalidArgumentException::class);
        $authenticator->createUser($this->directoryUser(), false, 0);
    }

    private function portal(int $id): AccessUrl
    {
        $portal = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($portal, $id);

        return $portal;
    }

    private function existingUser(AccessUrl $portal, bool $ldap = true): User
    {
        $user = (new User())->setUsername('directory-user')->setFirstname('Old')->setLastname('Name')
            ->setEmail('old@example.org')->setRoles(['ROLE_STUDENT'])->setPassword('existing-password-hash')->setCurrentUrl($portal)
        ;
        (new ReflectionProperty(User::class, 'id'))->setValue($user, 5);
        if ($ldap) {
            $user->addAuthSourceByAuthentication(UserAuthSource::LDAP, $portal);
        }

        return $user;
    }

    private function directoryUser(string $role = 'ROLE_STUDENT'): LdapUser
    {
        return new LdapUser(new Entry('uid=directory-user,dc=example', [
            'givenName' => ['Directory'], 'sn' => ['User'], 'mail' => ['directory-user@example.org'], 'role' => [$role],
        ]), 'directory-user', 'not-a-real-ldap-password', ['ROLE_STUDENT']);
    }

    private function authenticator(AccessUrl $portal, ?User $existing, bool $expectWrite): LdapAuthenticator
    {
        $urlRepo = $this->createStub(AccessUrlRepository::class);
        $urlRepo->method('getFirstId')->willReturn((int) $portal->getId());
        $urlRepo->method('find')->willReturn($portal);
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findOneBy')->willReturn($existing);
        $userRepo->method('findBy')->willReturn($existing ? [$existing] : []);
        $userRepo->method('canonicalize')->willReturn('directory-user');
        $root = new User();
        (new ReflectionProperty(User::class, 'id'))->setValue($root, 1);
        $userRepo->method('getRootUser')->willReturn($root);
        $userRepo->expects($expectWrite ? $this->once() : $this->never())->method('updateUser');
        $authenticator = (new ReflectionClass(LdapAuthenticator::class))->newInstanceWithoutConstructor();
        $this->set($authenticator, 'accessUrlHelper', new AccessUrlHelper($urlRepo, new RequestStack()));
        $this->set($authenticator, 'userRepo', $userRepo);
        $this->set($authenticator, 'entityManager', $this->createStub(EntityManagerInterface::class));
        $this->set($authenticator, 'dataCorrespondence', ['firstname' => 'givenName', 'lastname' => 'sn', 'email' => 'mail', 'role' => 'role']);

        return $authenticator;
    }

    private function set(LdapAuthenticator $authenticator, string $property, mixed $value): void
    {
        (new ReflectionProperty(LdapAuthenticator::class, $property))->setValue($authenticator, $value);
    }
}
