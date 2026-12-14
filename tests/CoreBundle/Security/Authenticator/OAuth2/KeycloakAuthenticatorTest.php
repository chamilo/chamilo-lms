<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\KeycloakAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * The Keycloak username is a claim the person may choose at the identity provider. A
 * login that asserts the username of a password account must not log into it, nor add
 * the Keycloak method to it, which would also void the auth source check made later.
 */
final class KeycloakAuthenticatorTest extends TestCase
{
    public function testUsernameClaimDoesNotTakeOverAnAdministrator(): void
    {
        $url = new AccessUrl();
        (new ReflectionProperty($url, 'id'))->setValue($url, 1);

        $admin = (new User())
            ->setUsername('admin')
            ->addRole('ROLE_ADMIN')
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;
        (new ReflectionProperty($admin, 'id'))->setValue($admin, 1);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?User => 'admin' === ($criteria['username'] ?? null) ? $admin : null
        );

        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('fetchUserFromToken')->willReturn(
            new KeycloakResourceOwner([
                'sub' => 'attacker-subject',
                'preferred_username' => 'admin',
                'email' => 'attacker@example.com',
                'given_name' => 'Attacker',
                'family_name' => 'Attacker',
            ])
        );

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn($url);
        $accessUrlHelper = new AccessUrlHelper($accessUrlRepo, new RequestStack());

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));
        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturn([]);

        $authenticator = (new ReflectionClass(KeycloakAuthenticator::class))->newInstanceWithoutConstructor();
        $this->set($authenticator, 'client', $client);
        $this->set($authenticator, 'userRepository', $userRepo);
        $this->set($authenticator, 'accessUrlHelper', $accessUrlHelper);
        $this->set($authenticator, 'entityManager', $this->createStub(EntityManagerInterface::class));
        $authenticator->setFederatedIdentityHelper(
            new FederatedIdentityHelper($extraFieldRepo, $valuesRepo, $userRepo, $accessUrlHelper)
        );

        try {
            (new ReflectionMethod($authenticator, 'userLoader'))
                ->invoke($authenticator, new AccessToken(['access_token' => 'token']))
            ;
            self::fail('A Keycloak username claim must not log into a password account.');
        } catch (CustomUserMessageAuthenticationException) {
        }

        self::assertSame([UserAuthSource::PLATFORM], $admin->getAuthSourcesAuthentications($url));
    }

    private function set(KeycloakAuthenticator $object, string $property, mixed $value): void
    {
        (new ReflectionProperty(AbstractAuthenticator::class, $property))->setValue($object, $value);
    }
}
