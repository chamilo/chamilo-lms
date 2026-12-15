<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\AzureAuthenticatorHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * access_url_rel_user and user_auth_source decide where an account may log in. An Azure
 * login links an existing account found by existing_user_verification_order (BT#23449),
 * but gives it the Azure method only on a URL it already belongs to, and never adds it
 * to the URL.
 */
final class AzureRegisterUserAccessUrlTest extends TestCase
{
    private AccessUrl $url;

    protected function setUp(): void
    {
        $this->url = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($this->url, 1);
    }

    #[DataProvider('updateUsersProvider')]
    public function testMemberOfTheUrlGetsTheAzureMethod(bool $updateUsers): void
    {
        $user = $this->existingUser();
        $user->setPortal((new AccessUrlRelUser())->setUser($user)->setUrl($this->url));

        $this->register($user, $updateUsers);

        self::assertContains(UserAuthSource::AZURE, $user->getAuthSourcesAuthentications($this->url));
    }

    #[DataProvider('updateUsersProvider')]
    public function testAccountOutsideTheUrlGetsNeitherTheMethodNorTheUrl(bool $updateUsers): void
    {
        $user = $this->existingUser();

        $this->register($user, $updateUsers);

        self::assertSame([UserAuthSource::PLATFORM], $user->getAuthSourcesAuthentications($this->url));
        self::assertFalse($this->url->hasUser($user));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function updateUsersProvider(): iterable
    {
        yield 'update_users on' => [true];

        yield 'update_users off' => [false];
    }

    private function existingUser(): User
    {
        $user = (new User())
            ->setUsername('jdoe@contoso.com')
            ->setEmail('jdoe@contoso.com')
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $this->url)
        ;
        (new ReflectionProperty(User::class, 'id'))->setValue($user, 7);

        return $user;
    }

    private function register(User $existingUser, bool $updateUsers): void
    {
        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn($this->url);
        $accessUrlHelper = new AccessUrlHelper($accessUrlRepo, new RequestStack());

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn(new ExtraField());

        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturn([]);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findByEmailCaseInsensitive')->willReturn($existingUser);

        $configHelper = new AuthenticationConfigHelper(
            new ParameterBag([
                'authentication' => [
                    'default' => [
                        'oauth2' => [
                            'azure' => [
                                'enabled' => true,
                                'tenant' => 'contoso.com',
                                'provisioning' => false,
                                'update_users' => $updateUsers,
                                'existing_user_verification_order' => '',
                            ],
                        ],
                    ],
                ],
            ]),
            $accessUrlHelper,
        );

        $helper = new AzureAuthenticatorHelper(
            $valuesRepo,
            $extraFieldRepo,
            $userRepo,
            $this->createStub(EntityManagerInterface::class),
            $accessUrlHelper,
            new LanguageHelper(
                $this->createStub(LanguageRepository::class),
                new RequestStack(),
                (new ReflectionClass(UserHelper::class))->newInstanceWithoutConstructor(),
            ),
            $configHelper,
        );

        $helper->registerUser([
            'givenName' => 'J',
            'surname' => 'Doe',
            'mail' => 'jdoe@contoso.com',
            'userPrincipalName' => 'jdoe@contoso.com',
            'mailNickname' => 'jdoe',
            'id' => 'object-id',
            'accountEnabled' => true,
        ]);
    }
}
