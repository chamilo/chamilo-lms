<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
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
 * must therefore never pick an arbitrary account: an empty e-mail reaches no account, and among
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

    public function testEmptyEmailDoesNotReachAnAccountWithoutEmail(): void
    {
        $withoutEmail = $this->member(5, 'noemail', '', [UserAuthSource::FACEBOOK]);

        $result = $this->load('', [$withoutEmail]);

        self::assertNotSame($withoutEmail, $result);
        self::assertNotContains($withoutEmail, array_column($this->bound, 0));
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
    private function load(?string $email, array $users): User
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

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn($this->url);
        $accessUrlHelper = new AccessUrlHelper($accessUrlRepo, new RequestStack());

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));

        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturn([]);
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
            new FederatedIdentityHelper($extraFieldRepo, $valuesRepo, $userRepo, $accessUrlHelper, $this->createStub(EntityManagerInterface::class))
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
