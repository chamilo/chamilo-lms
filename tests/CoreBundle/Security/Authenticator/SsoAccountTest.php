<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\AzureAuthenticatorHelper;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Chamilo\CoreBundle\Helpers\UserMergeHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\FacebookAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\GenericAuthenticator;
use Chamilo\Tests\ChamiloTestTrait;
use Cocur\Slugify\Slugify;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Provider\FacebookUser;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * An SSO account is found by the subject id of its provider. These tests follow the account in
 * the database through what the portal does to it (URLs, merge, deletion,
 * anonymization): the right person must keep the access, and nobody else may get it.
 */
final class SsoAccountTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private AccessUrl $mainUrl;
    private AccessUrl $secondUrl;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->mainUrl = $this->getAccessUrl();
        $this->secondUrl = (new AccessUrl())
            ->setUrl('https://second.example.com/')
            ->setDescription('Second URL')
            ->setActive(1)
            ->setCreator($this->getUser('admin'))
        ;
        $this->getEntityManager()->persist($this->secondUrl);
        $this->getEntityManager()->flush();
    }

    public function testGenericAccountLogsInOnEveryUrlOfTheProvider(): void
    {
        $urls = [(string) $this->mainUrl->getId(), (string) $this->secondUrl->getId()];

        $created = $this->loginGeneric($this->mainUrl, $urls);
        $found = $this->loginGeneric($this->secondUrl, $urls);

        self::assertSame($created, $found);
    }

    public function testGenericAccountRecoversAUrlThatTheProviderGivesBack(): void
    {
        $created = $this->loginGeneric($this->mainUrl, [(string) $this->mainUrl->getId()]);

        try {
            $this->loginGeneric($this->mainUrl, []);
        } catch (CustomUserMessageAuthenticationException) {
            // The provider removed the URL: this login may be refused.
        }

        self::assertSame($created, $this->loginGeneric($this->mainUrl, [(string) $this->mainUrl->getId()]));
    }

    public function testDeletedAccountWithTheSameObjectIdDoesNotBlockTheActiveOne(): void
    {
        $deleted = $this->createSsoUser('azure_deleted', $this->mainUrl, UserAuthSource::AZURE);
        $this->store($deleted, AzureAuthenticatorHelper::EXTRA_FIELD_AZURE_UID, 'uid-deleted');
        $deleted->setActive(User::SOFT_DELETED);
        $active = $this->createSsoUser('azure_active', $this->mainUrl, UserAuthSource::AZURE);
        $this->store($active, AzureAuthenticatorHelper::EXTRA_FIELD_AZURE_UID, 'uid-deleted');

        $found = $this->azure(false)->registerUser($this->azureInfo('azure_active', 'uid-deleted'));

        self::assertSame($active->getId(), $found->getId());
    }

    /**
     * The administration forms store an empty string in a text field without a value.
     */
    public function testEmptyObjectIdIsBoundOnLogin(): void
    {
        $user = $this->createSsoUser('azure_empty', $this->mainUrl, UserAuthSource::AZURE);
        $this->store($user, AzureAuthenticatorHelper::EXTRA_FIELD_AZURE_UID, '');
        $helper = $this->azure(false);

        $helper->registerUser($this->azureInfo('azure_empty', 'uid-empty'));

        self::assertSame('uid-empty', $helper->getStoredAzureUid($user));
    }

    /**
     * An address given to a new person must not open the account of the previous one.
     *
     * @dataProvider provideUpdateUsers
     */
    public function testReassignedAddressDoesNotOpenTheAccountOfThePreviousPerson(bool $updateUsers): void
    {
        $previous = $this->createSsoUser('azure_previous', $this->mainUrl, UserAuthSource::AZURE);
        $this->store($previous, AzureAuthenticatorHelper::EXTRA_FIELD_AZURE_UID, 'uid-previous');
        $helper = $this->azure($updateUsers);

        try {
            $helper->registerUser($this->azureInfo('azure_previous', 'uid-new-person'));
            self::fail('The login opened the account of another person.');
        } catch (CustomUserMessageAuthenticationException) {
        }

        self::assertSame('uid-previous', $helper->getStoredAzureUid($previous));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideUpdateUsers(): iterable
    {
        yield 'update_users on' => [true];

        yield 'update_users off' => [false];
    }

    public function testDeletedAccountWithTheSameAddressDoesNotBlockFacebook(): void
    {
        $deleted = $this->createSsoUser('fb_deleted', $this->mainUrl, UserAuthSource::FACEBOOK);
        $deleted->setEmail('fb@example.com')->setActive(User::SOFT_DELETED);
        $active = $this->createSsoUser('fb_active', $this->mainUrl, UserAuthSource::FACEBOOK);
        $active->setEmail('fb@example.com');
        $this->getEntityManager()->flush();

        self::assertSame($active->getId(), $this->loginFacebook('fb@example.com', 'fb-subject')->getId());
    }

    public function testMergedAccountKeepsTheLoginMethodOfTheOtherOne(): void
    {
        $kept = $this->createSsoUser('merge_kept', $this->mainUrl, UserAuthSource::PLATFORM);
        $merged = $this->createSsoUser('merge_gone', $this->mainUrl, UserAuthSource::FACEBOOK);
        $this->identity()->bind($merged, FederatedIdentityHelper::FIELD_FACEBOOK_ID, 'fb-merge');
        [$keptId, $mergedId] = [$kept->getId(), $merged->getId()];

        self::assertTrue(self::getContainer()->get(UserMergeHelper::class)->mergeUsers($keptId, $mergedId));
        $this->getEntityManager()->clear();

        self::assertSame($keptId, $this->loginFacebook('merge_kept@example.com', 'fb-merge')->getId());
    }

    /**
     * The next login of the person must not write their name back on the anonymized account.
     */
    public function testAnonymizedAccountLosesTheIdsOfTheProviders(): void
    {
        $user = $this->createSsoUser('anonymized', $this->mainUrl, UserAuthSource::KEYCLOAK);
        $this->identity()->bind($user, FederatedIdentityHelper::FIELD_KEYCLOAK_ID, 'kc-anonymized');
        $this->identity()->bind($user, GenericAuthenticator::EXTRA_FIELD_OAUTH2_ID, 'oauth-anonymized');
        $this->store($user, AzureAuthenticatorHelper::EXTRA_FIELD_AZURE_UID, 'uid-anonymized');
        $this->store($user, AzureAuthenticatorHelper::EXTRA_FIELD_ORGANISATION_EMAIL, 'anonymized@example.com');

        self::getContainer()->get(UserAnonymizationHelper::class)->anonymize($user);

        self::assertNull($this->identity()->findBoundUser(FederatedIdentityHelper::FIELD_KEYCLOAK_ID, 'kc-anonymized'));
        self::assertNull($this->identity()->findBoundUser(GenericAuthenticator::EXTRA_FIELD_OAUTH2_ID, 'oauth-anonymized'));
        self::assertNull($this->azure(false)->getStoredAzureUid($user));
        self::assertNull(
            $this->identity()->getStoredSubject($user, AzureAuthenticatorHelper::EXTRA_FIELD_ORGANISATION_EMAIL)
        );
    }

    /**
     * @param array<int, string> $urls the URLs that the provider returns for the person
     */
    private function loginGeneric(AccessUrl $currentUrl, array $urls): int
    {
        $config = [
            'enabled' => true,
            'allow_create_new_users' => true,
            'allow_update_user_info' => true,
            'resource_owner_username_field' => 'username',
            'resource_owner_urls_field' => 'urls',
        ] + array_fill_keys([
            'resource_owner_firstname_field',
            'resource_owner_lastname_field',
            'resource_owner_email_field',
            'resource_owner_status_field',
            'resource_owner_teacher_status_field',
            'resource_owner_sessadmin_status_field',
            'resource_owner_hr_status_field',
            'resource_owner_student_status_field',
            'resource_owner_anon_status_field',
        ], null);
        $owner = new GenericResourceOwner(['sub' => 'generic-subject', 'username' => 'generic_person', 'urls' => $urls], 'sub');

        $authenticator = $this->authenticator(GenericAuthenticator::class, $currentUrl, $owner, 'generic', $config);
        (new ReflectionProperty(GenericAuthenticator::class, 'accessUrlRepository'))
            ->setValue($authenticator, self::getContainer()->get(AccessUrlRepository::class))
        ;

        return $this->load($authenticator)->getId();
    }

    private function loginFacebook(string $email, string $subject): User
    {
        $owner = new FacebookUser(['id' => $subject, 'email' => $email, 'first_name' => 'F', 'last_name' => 'B']);
        $authenticator = $this->authenticator(FacebookAuthenticator::class, $this->mainUrl, $owner, 'facebook', []);
        (new ReflectionProperty(FacebookAuthenticator::class, 'slugify'))->setValue($authenticator, new Slugify());

        return $this->load($authenticator);
    }

    /**
     * Each login is a new request, so it starts without loaded entities.
     */
    private function load(AbstractAuthenticator $authenticator): User
    {
        $this->getEntityManager()->clear();

        return (new ReflectionMethod($authenticator, 'userLoader'))
            ->invoke($authenticator, new AccessToken(['access_token' => 'token']))
        ;
    }

    /**
     * @template T of AbstractAuthenticator
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $config
     *
     * @return T
     */
    private function authenticator(string $class, AccessUrl $currentUrl, object $owner, string $provider, array $config): AbstractAuthenticator
    {
        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('fetchUserFromToken')->willReturn($owner);

        $authenticator = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $values = [
            'client' => $client,
            'userRepository' => self::getContainer()->get(UserRepository::class),
            'accessUrlHelper' => $this->urlHelper($currentUrl),
            'authenticationConfigHelper' => $this->config($provider, $config),
            'entityManager' => $this->getEntityManager(),
        ];
        foreach ($values as $property => $value) {
            (new ReflectionProperty(AbstractAuthenticator::class, $property))->setValue($authenticator, $value);
        }
        $authenticator->setFederatedIdentityHelper($this->identity($currentUrl));

        return $authenticator;
    }

    private function azure(bool $updateUsers): AzureAuthenticatorHelper
    {
        return new AzureAuthenticatorHelper(
            self::getContainer()->get(ExtraFieldValuesRepository::class),
            self::getContainer()->get(ExtraFieldRepository::class),
            self::getContainer()->get(UserRepository::class),
            $this->getEntityManager(),
            $this->urlHelper($this->mainUrl),
            self::getContainer()->get(LanguageHelper::class),
            $this->config('azure', [
                'enabled' => true,
                'tenant' => 'contoso.com',
                'provisioning' => true,
                'update_users' => $updateUsers,
                'existing_user_verification_order' => '',
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function azureInfo(string $name, string $uid): array
    {
        return [
            'givenName' => 'Azure',
            'surname' => 'Person',
            'mail' => $name.'@example.com',
            'userPrincipalName' => $name,
            'mailNickname' => $name,
            'id' => $uid,
            'accountEnabled' => true,
        ];
    }

    private function identity(?AccessUrl $currentUrl = null): FederatedIdentityHelper
    {
        return new FederatedIdentityHelper(
            self::getContainer()->get(ExtraFieldRepository::class),
            self::getContainer()->get(ExtraFieldValuesRepository::class),
            self::getContainer()->get(UserRepository::class),
            $this->urlHelper($currentUrl ?? $this->mainUrl),
            $this->getEntityManager(),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function config(string $provider, array $config): AuthenticationConfigHelper
    {
        return new AuthenticationConfigHelper(
            new ParameterBag(['authentication' => ['default' => ['oauth2' => [$provider => $config]]]]),
            $this->urlHelper($this->mainUrl),
        );
    }

    /**
     * On the command line the helper always answers the first URL, so the test chooses which one it is.
     */
    private function urlHelper(AccessUrl $currentUrl): AccessUrlHelper
    {
        $id = $currentUrl->getId();
        $repository = $this->createStub(AccessUrlRepository::class);
        $repository->method('getFirstId')->willReturn($id);
        $repository->method('find')->willReturnCallback(
            fn (): ?AccessUrl => $this->getEntityManager()->find(AccessUrl::class, $id)
        );

        return new AccessUrlHelper($repository, new RequestStack());
    }

    private function createSsoUser(string $username, AccessUrl $url, string $authentication): User
    {
        $em = $this->getEntityManager();
        $user = self::getContainer()->get(UserRepository::class)->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(5)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getUser('admin'))
            ->addAuthSourceByAuthentication($authentication, $url)
        ;
        // Without a URL, the entity listener would add the first one.
        $user->setCurrentUrl($url);
        self::getContainer()->get(UserRepository::class)->updateUser($user);
        $em->refresh($user);

        return $user;
    }

    private function store(User $user, string $variable, string $value): void
    {
        $field = self::getContainer()->get(ExtraFieldRepository::class)->findByVariable(ExtraField::USER_FIELD_TYPE, $variable);
        self::getContainer()->get(ExtraFieldValuesRepository::class)->updateItemData($field, $user, $value);
    }
}
