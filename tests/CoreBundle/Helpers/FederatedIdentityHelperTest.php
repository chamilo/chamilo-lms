<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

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
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * A federated login asserts a username or an e-mail that the person may control at the
 * identity provider. Such a claim must never give an account a login method it does not
 * have: only the stored subject id, or an account the administrator already enrolled in
 * the provider and that is not bound yet, may be reached.
 */
final class FederatedIdentityHelperTest extends TestCase
{
    private const string FIELD = FederatedIdentityHelper::FIELD_KEYCLOAK_ID;

    private AccessUrl $url;

    protected function setUp(): void
    {
        $this->url = new AccessUrl();
        $this->setId($this->url, 1);
    }

    public function testStoredSubjectResolvesTheBoundAccount(): void
    {
        $bound = $this->user(7, [UserAuthSource::KEYCLOAK]);
        $other = $this->user(8, [UserAuthSource::KEYCLOAK]);

        $helper = $this->helper(subjectOwners: ['subject-7' => 7], users: [7 => $bound]);

        self::assertSame($bound, $helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'subject-7', $other));
    }

    public function testClaimCannotReachAnAccountWithoutTheProvider(): void
    {
        $admin = $this->user(1, [UserAuthSource::PLATFORM]);
        $valuesRepo = $this->createMock(ExtraFieldValuesRepository::class);
        $valuesRepo->expects(self::never())->method('updateItemData');

        $helper = $this->helper(valuesRepo: $valuesRepo);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        try {
            $helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'attacker', $admin);
        } finally {
            self::assertNotContains(UserAuthSource::KEYCLOAK, $admin->getAuthSourcesAuthentications($this->url));
        }
    }

    public function testClaimCannotReachAnAccountBoundToAnotherSubject(): void
    {
        $victim = $this->user(5, [UserAuthSource::KEYCLOAK]);

        $helper = $this->helper(storedSubjects: [5 => 'victim-subject'], users: [5 => $victim]);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'attacker', $victim);
    }

    public function testEnrolledAccountWithoutSubjectIsBoundOnItsFirstLogin(): void
    {
        $enrolled = $this->user(5, [UserAuthSource::KEYCLOAK]);
        $valuesRepo = $this->createMock(ExtraFieldValuesRepository::class);
        $valuesRepo->expects(self::once())->method('updateItemData')
            ->with(self::isInstanceOf(ExtraField::class), $enrolled, 'subject-5')
        ;

        $helper = $this->helper(valuesRepo: $valuesRepo);

        self::assertSame($enrolled, $helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'subject-5', $enrolled));
    }

    public function testBoundAccountOutsideTheUrlCannotLogIn(): void
    {
        $bound = $this->user(7, [UserAuthSource::KEYCLOAK], member: false);

        $helper = $this->helper(subjectOwners: ['subject-7' => 7], users: [7 => $bound]);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'subject-7', null);
    }

    public function testEnrolledAccountOutsideTheUrlIsNotBound(): void
    {
        $enrolled = $this->user(5, [UserAuthSource::KEYCLOAK], member: false);
        $valuesRepo = $this->createMock(ExtraFieldValuesRepository::class);
        $valuesRepo->expects(self::never())->method('updateItemData');

        $helper = $this->helper(valuesRepo: $valuesRepo);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'subject-5', $enrolled);
    }

    /**
     * The extra field column compares without case, but a provider subject may not.
     */
    public function testSubjectDifferingOnlyInCaseIsAnotherPerson(): void
    {
        $bound = $this->user(7, [UserAuthSource::KEYCLOAK]);

        $helper = $this->helper(subjectOwners: ['abc123' => 7], storedValues: ['abc123' => 'AbC123'], users: [7 => $bound]);

        self::assertNull($helper->findBoundUser(self::FIELD, 'abc123'));
        self::assertSame([], $helper->findHolderIds(self::FIELD, 'abc123'));
    }

    public function testNoAccountMeansTheCallerCreatesOne(): void
    {
        self::assertNull($this->helper()->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'new-subject', null));
    }

    public function testMissingUnknownExtraFieldFailsClosed(): void
    {
        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn(null);

        $helper = $this->helper(extraFieldRepo: $extraFieldRepo);

        $this->expectException(AuthenticationException::class);

        $helper->resolve(UserAuthSource::OAUTH2, 'oauth2_id', 'subject', null);
    }

    /**
     * 3.0 adds no migration for the Keycloak and Facebook fields: an upgraded platform
     * gets them on the first login, hidden from the user and not editable.
     */
    public function testMissingProviderFieldIsCreatedOnFirstUse(): void
    {
        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn(null);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with(self::callback(
            static fn (ExtraField $field): bool => self::FIELD === $field->getVariable()
                && ExtraField::USER_FIELD_TYPE === $field->getItemType()
                && !$field->isChangeable()
                && !$field->isVisibleToSelf()
                && !$field->isVisibleToOthers()
        ));
        $entityManager->expects(self::once())->method('flush');

        $helper = $this->helper(extraFieldRepo: $extraFieldRepo, entityManager: $entityManager);

        self::assertNull($helper->resolve(UserAuthSource::KEYCLOAK, self::FIELD, 'subject', null));
    }

    /**
     * @param array<string, int>    $subjectOwners  subject => user id
     * @param array<int, string>    $storedSubjects user id => stored subject
     * @param array<string, string> $storedValues   searched subject => value as stored
     * @param array<int, User>      $users
     */
    private function helper(
        array $subjectOwners = [],
        array $storedSubjects = [],
        array $storedValues = [],
        array $users = [],
        ?ExtraFieldValuesRepository $valuesRepo = null,
        ?ExtraFieldRepository $extraFieldRepo = null,
        ?EntityManagerInterface $entityManager = null,
    ): FederatedIdentityHelper {
        if (null === $extraFieldRepo) {
            $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
            $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));
        }

        $valuesRepo ??= $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturnCallback(
            fn (ExtraField $field, int|string|null $value): array => isset($subjectOwners[$value])
                ? [$this->value($subjectOwners[$value], $storedValues[$value] ?? (string) $value)]
                : []
        );
        $valuesRepo->method('getValueByVariableAndItem')->willReturnCallback(
            fn (string $variable, int $itemId): ?ExtraFieldValues => isset($storedSubjects[$itemId])
                ? $this->value($itemId, $storedSubjects[$itemId])
                : null
        );

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('find')->willReturnCallback(static fn (int $id): ?User => $users[$id] ?? null);

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn($this->url);

        return new FederatedIdentityHelper(
            $extraFieldRepo,
            $valuesRepo,
            $userRepo,
            new AccessUrlHelper($accessUrlRepo, new RequestStack()),
            $entityManager ?? $this->createStub(EntityManagerInterface::class),
        );
    }

    /**
     * @param array<int, string> $authentications
     */
    private function user(int $id, array $authentications, bool $member = true): User
    {
        $user = (new User())->setUsername('user'.$id);
        $this->setId($user, $id);

        if ($member) {
            $user->setPortal((new AccessUrlRelUser())->setUser($user)->setUrl($this->url));
        }

        foreach ($authentications as $authentication) {
            $user->addAuthSourceByAuthentication($authentication, $this->url);
        }

        return $user;
    }

    private function value(int $itemId, string $fieldValue): ExtraFieldValues
    {
        $value = $this->createStub(ExtraFieldValues::class);
        $value->method('getItemId')->willReturn($itemId);
        $value->method('getFieldValue')->willReturn($fieldValue);

        return $value;
    }

    private function setId(object $entity, int $id): void
    {
        (new ReflectionProperty($entity, 'id'))->setValue($entity, $id);
    }
}
