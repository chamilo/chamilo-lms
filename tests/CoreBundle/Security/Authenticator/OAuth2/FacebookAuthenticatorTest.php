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
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\FacebookAuthenticator;
use Cocur\Slugify\SlugifyInterface;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Provider\FacebookUser;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Chamilo does not keep e-mails unique and Facebook may return an empty e-mail. The e-mail claim
 * must therefore never pick an arbitrary account: a missing e-mail reaches no account, and among
 * accounts that share one, only the account enrolled in Facebook may be linked.
 */
final class FacebookAuthenticatorTest extends TestCase
{
    private AccessUrl $url;

    /**
     * @var array<int, array{0: User, 1: ?string}>
     */
    private array $bound = [];

    protected function setUp(): void
    {
        $this->url = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($this->url, 1);
    }

    /**
     * Facebook returns no e-mail when the person refuses the permission or registered with a phone
     * number. A Chamilo account needs one, so the login stops with a message instead of an error 500.
     */
    #[DataProvider('missingEmails')]
    public function testMissingEmailCreatesAndReachesNoAccount(?string $email): void
    {
        $withoutEmail = $this->member(5, 'noemail', '', [UserAuthSource::FACEBOOK]);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        try {
            $this->load($email, [$withoutEmail]);
        } finally {
            self::assertSame([], $this->bound);
        }
    }

    #[DataProvider('missingEmails')]
    public function testMissingEmailKeepsTheEmailAndUsernameOfABoundAccount(?string $email): void
    {
        $bound = $this->member(5, 'jdoe', 'jdoe@example.com', [UserAuthSource::FACEBOOK]);

        $result = $this->load($email, [$bound], $bound);

        self::assertSame($bound, $result);
        self::assertSame('jdoe@example.com', $result->getEmail());
        self::assertSame('jdoe', $result->getUsername());
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function missingEmails(): array
    {
        return ['no e-mail' => [null], 'empty e-mail' => ['']];
    }

    /**
     * Facebook knows nothing about Chamilo roles: a login must not turn a teacher into a student.
     */
    public function testLoginKeepsTheStatusAndRolesOfAnExistingAccount(): void
    {
        $teacher = $this->member(5, 'teacher', 'teacher@example.com', [UserAuthSource::FACEBOOK]);
        $teacher->setStatus(COURSEMANAGER)->setRoleFromStatus(COURSEMANAGER);
        $roles = $teacher->getRoles();

        $result = $this->load('teacher@example.com', [$teacher]);

        self::assertSame($teacher, $result);
        self::assertSame(COURSEMANAGER, $result->getStatus());
        self::assertSame($roles, $result->getRoles());
    }

    public function testNewAccountIsAStudent(): void
    {
        $result = $this->load('new@example.com', []);

        self::assertSame(STUDENT, $result->getStatus());
        self::assertContains('ROLE_STUDENT', $result->getRoles());
        self::assertSame('new@example.com', $result->getEmail());
    }

    public function testSharedEmailLinksTheAccountEnrolledInFacebook(): void
    {
        $passwordAccount = $this->member(5, 'jdoe', 'shared@example.com', [UserAuthSource::PLATFORM]);
        $facebookAccount = $this->member(9, 'jdoe2', 'shared@example.com', [UserAuthSource::FACEBOOK]);

        $result = $this->load('shared@example.com', [$passwordAccount, $facebookAccount]);

        self::assertSame($facebookAccount, $result);
        self::assertSame([[$facebookAccount, 'facebook-id']], $this->bound);
    }

    public function testSharedEmailEnrolledTwiceIsRefused(): void
    {
        $first = $this->member(5, 'jdoe', 'shared@example.com', [UserAuthSource::FACEBOOK]);
        $second = $this->member(9, 'jdoe2', 'shared@example.com', [UserAuthSource::FACEBOOK]);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        try {
            $this->load('shared@example.com', [$first, $second]);
        } finally {
            self::assertSame([], $this->bound);
        }
    }

    /**
     * @param array<int, User> $users
     */
    private function load(?string $email, array $users, ?User $boundUser = null): User
    {
        $root = new User();
        (new ReflectionProperty(User::class, 'id'))->setValue($root, 1);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('getRootUser')->willReturn($root);
        $userRepo->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => array_values(array_filter(
                $users,
                static fn (User $user): bool => $user->getEmail() === ($criteria['email'] ?? false)
            ))
        );
        $userRepo->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use ($users): ?User {
                foreach ($users as $user) {
                    $key = array_key_first($criteria);
                    $value = 'email' === $key ? $user->getEmail() : $user->getUsername();

                    if ($value === $criteria[$key]) {
                        return $user;
                    }
                }

                return null;
            }
        );

        $userRepo->method('find')->willReturn($boundUser);

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn($this->url);
        $accessUrlHelper = new AccessUrlHelper($accessUrlRepo, new RequestStack());

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));

        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $boundValues = [];
        if (null !== $boundUser) {
            $boundValues[] = (new ExtraFieldValues())->setItemId((int) $boundUser->getId())->setFieldValue('facebook-id');
        }
        $valuesRepo->method('findByVariableAndValue')->willReturn($boundValues);
        $valuesRepo->method('updateItemData')->willReturnCallback(
            function (ExtraField $field, User $user, ?string $data): null {
                $this->bound[] = [$user, $data];

                return null;
            }
        );

        $owner = $this->createStub(FacebookUser::class);
        $owner->method('getFirstName')->willReturn('First');
        $owner->method('getLastName')->willReturn('Last');
        $owner->method('getEmail')->willReturn($email);
        $owner->method('getId')->willReturn('facebook-id');

        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('fetchUserFromToken')->willReturn($owner);
        $registry = $this->createStub(ClientRegistry::class);
        $registry->method('getClient')->willReturn($client);

        $slugify = $this->createStub(SlugifyInterface::class);
        $slugify->method('slugify')->willReturnArgument(0);

        $authenticator = new FacebookAuthenticator(
            $registry,
            $this->createStub(RouterInterface::class),
            $userRepo,
            new AuthenticationConfigHelper(new ParameterBag([]), $accessUrlHelper),
            $accessUrlHelper,
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $slugify,
        );
        $authenticator->setFederatedIdentityHelper(
            new FederatedIdentityHelper($extraFieldRepo, $valuesRepo, $userRepo, $accessUrlHelper)
        );

        return (new ReflectionMethod($authenticator, 'userLoader'))
            ->invoke($authenticator, new AccessToken(['access_token' => 'token']))
        ;
    }

    /**
     * @param array<int, string> $authentications
     */
    private function member(int $id, string $username, string $email, array $authentications): User
    {
        $user = (new User())->setUsername($username)->setEmail($email);
        (new ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setPortal((new AccessUrlRelUser())->setUser($user)->setUrl($this->url));

        foreach ($authentications as $authentication) {
            $user->addAuthSourceByAuthentication($authentication, $this->url);
        }

        return $user;
    }
}
