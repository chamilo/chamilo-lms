<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\GenericAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * The generic OAuth2 login links an existing account by its stored oauth2_id, or by the
 * username claim only when the account is already enrolled in the provider. It never
 * gives an existing account an access URL: access_url_rel_user and user_auth_source
 * decide where it may log in, and a refused login leaves the account untouched.
 */
final class GenericAuthenticatorTest extends TestCase
{
    private AccessUrl $url;

    /**
     * @var array<int, array{0: User, 1: string}>
     */
    private array $bound = [];

    protected function setUp(): void
    {
        $this->url = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($this->url, 1);
    }

    public function testEnrolledAccountWithoutIdIsLinkedInsteadOfDuplicated(): void
    {
        $existing = $this->user(3, 'jdoe', [UserAuthSource::OAUTH2]);

        $result = $this->load($existing, holderIds: []);

        self::assertSame($existing, $result);
        self::assertSame([[$existing, 'subject-jdoe']], $this->bound);
    }

    public function testPasswordAccountIsRefusedInsteadOfDuplicated(): void
    {
        $existing = $this->user(3, 'jdoe', [UserAuthSource::PLATFORM]);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        try {
            $this->load($existing, holderIds: []);
        } finally {
            self::assertSame([UserAuthSource::PLATFORM], $existing->getAuthSourcesAuthentications($this->url));
        }
    }

    public function testBoundAccountOfAnotherUrlIsRefusedUntouched(): void
    {
        $otherUrl = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($otherUrl, 2);

        $existing = $this->user(3, 'jdoe', [], member: false);
        $existing->addAuthSourceByAuthentication(UserAuthSource::OAUTH2, $otherUrl);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        try {
            $this->load($existing, holderIds: [3]);
        } finally {
            self::assertSame('J', $existing->getFirstname());
            self::assertSame([], $existing->getAuthSourcesAuthentications($this->url));
            self::assertFalse($this->url->hasUser($existing));
        }
    }

    /**
     * With allow_existing_user_match_by_username, the admin trusts the provider's usernames:
     * an account of this URL without password login is linked and gets the method, so the
     * login also passes the auth source check.
     */
    public function testTrustedUsernameLinksAnAccountOfThisUrlAndEnrollsIt(): void
    {
        $existing = $this->user(3, 'jdoe', [UserAuthSource::LDAP]);

        $result = $this->load($existing, holderIds: [], trustUsername: true);

        self::assertSame($existing, $result);
        self::assertContains(UserAuthSource::OAUTH2, $existing->getAuthSourcesAuthentications($this->url));
        self::assertSame([[$existing, 'subject-jdoe']], $this->bound);
    }

    public function testTrustedUsernameDoesNotLinkAnAccountOfAnotherUrl(): void
    {
        $existing = $this->user(3, 'jdoe', [], member: false);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        try {
            $this->load($existing, holderIds: [], trustUsername: true);
        } finally {
            self::assertSame([], $this->bound);
            self::assertSame([], $existing->getAuthSourcesAuthentications($this->url));
        }
    }

    /**
     * @param array<int, int> $holderIds
     */
    private function load(User $existing, array $holderIds, bool $trustUsername = false): User
    {
        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?User => $existing->getUsername() === ($criteria['username'] ?? null) ? $existing : null
        );
        $userRepo->method('find')->willReturnCallback(
            static fn (int $id): ?User => $existing->getId() === $id ? $existing : null
        );

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn($this->url);
        $accessUrlHelper = new AccessUrlHelper($accessUrlRepo, new RequestStack());

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));

        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturnCallback(
            fn (): array => array_map(fn (int $id): ExtraFieldValues => $this->value($id), $holderIds)
        );
        $valuesRepo->method('updateItemData')->willReturnCallback(
            function (ExtraField $field, User $user, ?string $data): null {
                $this->bound[] = [$user, $data];

                return null;
            }
        );

        $configHelper = new AuthenticationConfigHelper(
            new ParameterBag([
                'authentication' => [
                    'default' => [
                        'oauth2' => [
                            'generic' => [
                                'enabled' => true,
                                'allow_create_new_users' => true,
                                'allow_update_user_info' => true,
                                'allow_existing_user_match_by_username' => $trustUsername,
                                'resource_owner_username_field' => 'preferred_username',
                                'resource_owner_firstname_field' => 'given_name',
                                'resource_owner_lastname_field' => null,
                                'resource_owner_email_field' => null,
                                'resource_owner_status_field' => null,
                                'resource_owner_teacher_status_field' => null,
                                'resource_owner_sessadmin_status_field' => null,
                                'resource_owner_hr_status_field' => null,
                                'resource_owner_student_status_field' => null,
                                'resource_owner_anon_status_field' => null,
                                'resource_owner_urls_field' => null,
                            ],
                        ],
                    ],
                ],
            ]),
            $accessUrlHelper,
        );

        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('fetchUserFromToken')->willReturn(
            new GenericResourceOwner(['sub' => 'subject-jdoe', 'preferred_username' => 'jdoe', 'given_name' => 'Token'], 'sub')
        );

        $authenticator = (new ReflectionClass(GenericAuthenticator::class))->newInstanceWithoutConstructor();
        $this->set($authenticator, 'client', $client);
        $this->set($authenticator, 'userRepository', $userRepo);
        $this->set($authenticator, 'accessUrlHelper', $accessUrlHelper);
        $this->set($authenticator, 'authenticationConfigHelper', $configHelper);
        $this->set($authenticator, 'entityManager', $this->createStub(EntityManagerInterface::class));
        $authenticator->setFederatedIdentityHelper(
            new FederatedIdentityHelper($extraFieldRepo, $valuesRepo, $userRepo, $accessUrlHelper, $this->createStub(EntityManagerInterface::class))
        );

        return (new ReflectionMethod($authenticator, 'userLoader'))
            ->invoke($authenticator, new AccessToken(['access_token' => 'token']))
        ;
    }

    /**
     * @param array<int, string> $authentications
     */
    private function user(int $id, string $username, array $authentications, bool $member = true): User
    {
        $user = (new User())->setUsername($username)->setFirstname('J')->setLastname('Doe')->setEmail($username.'@example.com');
        (new ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        if ($member) {
            $user->setPortal((new AccessUrlRelUser())->setUser($user)->setUrl($this->url));
        }

        foreach ($authentications as $authentication) {
            $user->addAuthSourceByAuthentication($authentication, $this->url);
        }

        return $user;
    }

    private function value(int $itemId): ExtraFieldValues
    {
        $value = $this->createStub(ExtraFieldValues::class);
        $value->method('getItemId')->willReturn($itemId);
        $value->method('getFieldValue')->willReturn('subject-jdoe');

        return $value;
    }

    private function set(GenericAuthenticator $object, string $property, mixed $value): void
    {
        (new ReflectionProperty(AbstractAuthenticator::class, $property))->setValue($object, $value);
    }
}
