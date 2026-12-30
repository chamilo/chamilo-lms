<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\Ldap;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Security\LdapUser;

/**
 * access_url_rel_user decides on which URL an account may log in. An LDAP login on a URL
 * the account does not belong to must not add it there.
 */
final class LdapAuthenticatorAccessUrlTest extends TestCase
{
    public function testExistingAccountIsNotAddedToTheCurrentUrl(): void
    {
        $url = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($url, 2);

        $existing = (new User())->setUsername('jdoe')->setFirstname('J')->setLastname('Doe')->setEmail('jdoe@example.com');
        (new ReflectionProperty(User::class, 'id'))->setValue($existing, 5);

        $this->createUser($existing, $url);

        self::assertFalse($url->hasUser($existing));
    }

    public function testNewAccountIsAddedToTheCurrentUrl(): void
    {
        $url = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($url, 2);

        $user = $this->createUser(null, $url);

        self::assertTrue($url->hasUser($user));
    }

    private function createUser(?User $existing, AccessUrl $url): User
    {
        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn($url->getId());
        $accessUrlRepo->method('find')->willReturn($url);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findOneBy')->willReturn($existing);
        $root = new User();
        (new ReflectionProperty(User::class, 'id'))->setValue($root, 1);
        $userRepo->method('getRootUser')->willReturn($root);

        $authenticator = (new ReflectionClass(LdapAuthenticator::class))->newInstanceWithoutConstructor();
        $this->set($authenticator, 'accessUrlHelper', new AccessUrlHelper($accessUrlRepo, new RequestStack()));
        $this->set($authenticator, 'userRepo', $userRepo);
        $this->set($authenticator, 'entityManager', $this->createStub(EntityManagerInterface::class));
        $this->set($authenticator, 'synchUserRoleOnUpdate', false);

        return $authenticator->createUser(
            new LdapUser(new Entry('uid=jdoe,dc=example,dc=com', []), 'jdoe', 'secret', ['ROLE_STUDENT'])
        );
    }

    private function set(LdapAuthenticator $authenticator, string $property, mixed $value): void
    {
        (new ReflectionProperty(LdapAuthenticator::class, $property))->setValue($authenticator, $value);
    }
}
