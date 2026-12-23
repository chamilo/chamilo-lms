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
use PHPUnit\Framework\Attributes\DataProvider;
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
        $url = $this->url(1);

        $admin = (new User())
            ->setUsername('admin')
            ->addRole('ROLE_ADMIN')
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;
        (new ReflectionProperty($admin, 'id'))->setValue($admin, 1);

        try {
            $this->load($admin, 'attacker-subject', [], $url);
            self::fail('A Keycloak username claim must not log into a password account.');
        } catch (CustomUserMessageAuthenticationException) {
        }

        self::assertSame([UserAuthSource::PLATFORM], $admin->getAuthSourcesAuthentications($url));
    }

    /**
     * access_url_rel_user and user_auth_source decide where an account may log in: a
     * Keycloak login on another URL is refused before it changes the account.
     */
    public function testBoundAccountOfAnotherUrlIsRefusedUntouched(): void
    {
        $homeUrl = $this->url(1);
        $otherUrl = $this->url(2);

        $user = $this->member(5, 'jdoe', $homeUrl);

        try {
            $this->load($user, 'subject-jdoe', [5], $otherUrl);
            self::fail('A Keycloak login must not reach an account of another URL.');
        } catch (CustomUserMessageAuthenticationException) {
        }

        self::assertSame('jdoe@example.com', $user->getEmail());
        self::assertSame([], $user->getAuthSourcesAuthentications($otherUrl));
        self::assertFalse($otherUrl->hasUser($user));
    }

    /**
     * A username renamed at the provider may belong to another local account: the bound
     * account keeps its own, instead of breaking the unique username on every login.
     */
    public function testRenamedUsernameHeldByAnotherAccountIsNotTaken(): void
    {
        $url = $this->url(1);
        $alice = $this->member(5, 'alice', $url);
        $bob = $this->member(6, 'bob', $url);

        $result = $this->load($alice, 'subject-alice', [5], $url, preferredUsername: 'bob', otherUsers: [$bob]);

        self::assertSame($alice, $result);
        self::assertSame('alice', $alice->getUsername());
        self::assertSame('bob', $bob->getUsername());
    }

    public function testRenamedUsernameIsAppliedWhenFree(): void
    {
        $url = $this->url(1);
        $alice = $this->member(5, 'alice', $url);

        $this->load($alice, 'subject-alice', [5], $url, preferredUsername: 'alice.new');

        self::assertSame('alice.new', $alice->getUsername());
    }

    /**
     * This login reads no roles from Keycloak: it must not turn a teacher into a student.
     */
    public function testLoginKeepsTheStatusAndRolesOfAnExistingAccount(): void
    {
        $url = $this->url(1);
        $teacher = $this->member(5, 'teacher', $url);
        $teacher->setStatus(COURSEMANAGER)->setRoleFromStatus(COURSEMANAGER);
        $roles = $teacher->getRoles();

        $result = $this->load($teacher, 'subject-teacher', [5], $url);

        self::assertSame($teacher, $result);
        self::assertSame(COURSEMANAGER, $result->getStatus());
        self::assertSame($roles, $result->getRoles());
    }

    public function testNewAccountIsAStudent(): void
    {
        $url = $this->url(1);

        $result = $this->load($this->member(5, 'other', $url), 'subject-new', [], $url, preferredUsername: 'new');

        self::assertSame('new', $result->getUsername());
        self::assertSame(STUDENT, $result->getStatus());
        self::assertContains('ROLE_STUDENT', $result->getRoles());
    }

    /**
     * The e-mail is optional in Keycloak, but a Chamilo account needs one: the login stops with a
     * message instead of an error 500.
     */
    #[DataProvider('missingEmails')]
    public function testMissingEmailCreatesNoAccount(?string $email): void
    {
        $url = $this->url(1);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $this->load($this->member(5, 'other', $url), 'subject-new', [], $url, preferredUsername: 'new', email: $email);
    }

    #[DataProvider('missingEmails')]
    public function testMissingEmailKeepsTheEmailOfABoundAccount(?string $email): void
    {
        $url = $this->url(1);
        $alice = $this->member(5, 'alice', $url);

        $result = $this->load($alice, 'subject-alice', [5], $url, email: $email);

        self::assertSame($alice, $result);
        self::assertSame('alice@example.com', $result->getEmail());
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function missingEmails(): array
    {
        return ['no e-mail' => [null], 'empty e-mail' => ['']];
    }

    /**
     * @param array<int, int>  $holderIds  users that hold the subject in keycloak_id
     * @param array<int, User> $otherUsers
     */
    private function load(
        User $existing,
        string $subject,
        array $holderIds,
        AccessUrl $currentUrl,
        ?string $preferredUsername = null,
        array $otherUsers = [],
        ?string $email = 'someone@example.com',
    ): User {
        $users = [$existing, ...$otherUsers];
        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use ($users): ?User {
                foreach ($users as $user) {
                    if ($user->getUsername() === ($criteria['username'] ?? null)) {
                        return $user;
                    }
                }

                return null;
            }
        );
        $userRepo->method('getRootUser')->willReturn($existing);
        $userRepo->method('find')->willReturnCallback(
            static fn (int $id): ?User => $existing->getId() === $id ? $existing : null
        );

        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('fetchUserFromToken')->willReturn(
            new KeycloakResourceOwner([
                'sub' => $subject,
                'preferred_username' => $preferredUsername ?? $existing->getUsername(),
                'email' => $email,
                'given_name' => 'Some',
                'family_name' => 'One',
            ])
        );

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn($currentUrl->getId());
        $accessUrlRepo->method('find')->willReturn($currentUrl);
        $accessUrlHelper = new AccessUrlHelper($accessUrlRepo, new RequestStack());

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));
        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturnCallback(
            fn (): array => array_map(function (int $id) use ($subject): ExtraFieldValues {
                $value = $this->createStub(ExtraFieldValues::class);
                $value->method('getItemId')->willReturn($id);
                $value->method('getFieldValue')->willReturn($subject);

                return $value;
            }, $holderIds)
        );

        $authenticator = (new ReflectionClass(KeycloakAuthenticator::class))->newInstanceWithoutConstructor();
        $this->set($authenticator, 'client', $client);
        $this->set($authenticator, 'userRepository', $userRepo);
        $this->set($authenticator, 'accessUrlHelper', $accessUrlHelper);
        $this->set($authenticator, 'entityManager', $this->createStub(EntityManagerInterface::class));
        $authenticator->setFederatedIdentityHelper(
            new FederatedIdentityHelper($extraFieldRepo, $valuesRepo, $userRepo, $accessUrlHelper)
        );

        return (new ReflectionMethod($authenticator, 'userLoader'))
            ->invoke($authenticator, new AccessToken(['access_token' => 'token']))
        ;
    }

    private function member(int $id, string $username, AccessUrl $url): User
    {
        $user = (new User())
            ->setUsername($username)
            ->setEmail($username.'@example.com')
            ->addAuthSourceByAuthentication(UserAuthSource::KEYCLOAK, $url)
        ;
        (new ReflectionProperty($user, 'id'))->setValue($user, $id);
        $user->setPortal((new AccessUrlRelUser())->setUser($user)->setUrl($url));

        return $user;
    }

    private function url(int $id): AccessUrl
    {
        $url = new AccessUrl();
        (new ReflectionProperty($url, 'id'))->setValue($url, $id);

        return $url;
    }

    private function set(KeycloakAuthenticator $object, string $property, mixed $value): void
    {
        (new ReflectionProperty(AbstractAuthenticator::class, $property))->setValue($object, $value);
    }
}
