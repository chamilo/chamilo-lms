<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Resolves the local account of a federated login by the provider's stable subject id,
 * stored in a user extra field. A username or e-mail asserted by the provider may only
 * reach an account that is already enrolled in that provider and not yet bound, so an
 * account never gains a login method from a token.
 */
readonly class FederatedIdentityHelper
{
    public const string FIELD_KEYCLOAK_ID = 'keycloak_id';
    public const string FIELD_FACEBOOK_ID = 'facebook_id';

    /**
     * Fields this helper creates on first use: 3.0 adds no migration for them.
     */
    private const array FIELD_LABELS = [
        self::FIELD_KEYCLOAK_ID => 'Keycloak ID',
        self::FIELD_FACEBOOK_ID => 'Facebook ID',
    ];

    private const string NOT_LINKED_MESSAGE = 'This account is not linked to this login method. Please contact the portal administrators.';

    public function __construct(
        private ExtraFieldRepository $extraFieldRepo,
        private ExtraFieldValuesRepository $extraFieldValuesRepo,
        private UserRepository $userRepository,
        private AccessUrlHelper $accessUrlHelper,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Returns the account to log in, or null when the caller has to create one. An
     * existing account is returned only if it may log in here, so the caller can write
     * to it.
     *
     * @param string    $authentication the UserAuthSource authentication of the provider
     * @param string    $fieldVariable  the user extra field holding the provider subject
     * @param User|null $claimMatch     the account found by the provider's username or e-mail
     */
    public function resolve(string $authentication, string $fieldVariable, string $subject, ?User $claimMatch): ?User
    {
        if ('' === $subject) {
            throw new AuthenticationException('The provider returned no subject identifier.');
        }

        $boundUser = $this->findBoundUser($fieldVariable, $subject);

        if (null !== $boundUser) {
            $this->assertMayLogIn($boundUser, $authentication);

            return $boundUser;
        }

        if (null === $claimMatch) {
            return null;
        }

        if (null !== $this->getStoredSubject($claimMatch, $fieldVariable)) {
            throw new CustomUserMessageAuthenticationException(self::NOT_LINKED_MESSAGE);
        }

        $this->assertMayLogIn($claimMatch, $authentication);

        $this->bind($claimMatch, $fieldVariable, $subject);

        return $claimMatch;
    }

    /**
     * access_url_rel_user and user_auth_source decide where an existing account may log
     * in. Checked before any write, so a refused login leaves the account untouched.
     */
    public function assertMayLogIn(User $user, string $authentication): void
    {
        $currentUrl = $this->accessUrlHelper->getCurrent();

        $enrolled = \in_array($authentication, $user->getAuthSourcesAuthentications($currentUrl), true);

        if (!$enrolled || !$this->belongsToCurrentUrl($user)) {
            throw new CustomUserMessageAuthenticationException(self::NOT_LINKED_MESSAGE);
        }
    }

    public function belongsToCurrentUrl(User $user): bool
    {
        $currentUrlId = $this->accessUrlHelper->getCurrent()?->getId();

        return $user->getPortals()->exists(
            static fn (int $key, AccessUrlRelUser $relation): bool => $relation->getUrl()?->getId() === $currentUrlId
        );
    }

    public function findBoundUser(string $fieldVariable, string $subject): ?User
    {
        /** @var array<ExtraFieldValues> $values */
        $values = $this->extraFieldValuesRepo->findByVariableAndValue($this->getField($fieldVariable), $subject, all: true) ?? [];

        foreach ($this->filterExactValues($values, $subject) as $value) {
            $user = $this->userRepository->find($value->getItemId());

            if (null !== $user && User::SOFT_DELETED !== $user->getActive()) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Ids of every account that holds the subject, soft-deleted ones included.
     *
     * @return array<int, int>
     */
    public function findHolderIds(string $fieldVariable, string $subject): array
    {
        /** @var array<ExtraFieldValues> $values */
        $values = $this->extraFieldValuesRepo->findByVariableAndValue($this->getField($fieldVariable), $subject, all: true) ?? [];

        return array_map(
            static fn (ExtraFieldValues $value): int => (int) $value->getItemId(),
            $this->filterExactValues($values, $subject)
        );
    }

    public function getStoredSubject(User $user, string $fieldVariable): ?string
    {
        $value = $this->extraFieldValuesRepo
            ->getValueByVariableAndItem($fieldVariable, (int) $user->getId(), ExtraField::USER_FIELD_TYPE)
            ?->getFieldValue()
        ;

        return null === $value || '' === $value ? null : $value;
    }

    public function bind(User $user, string $fieldVariable, string $subject): void
    {
        $this->extraFieldValuesRepo->updateItemData($this->getField($fieldVariable), $user, $subject);
    }

    /**
     * The column compares without case, but a subject id may be case-sensitive.
     *
     * @param array<ExtraFieldValues> $values
     *
     * @return array<ExtraFieldValues>
     */
    private function filterExactValues(array $values, string $subject): array
    {
        return array_values(array_filter(
            $values,
            static fn (ExtraFieldValues $value): bool => $subject === $value->getFieldValue()
        ));
    }

    private function getField(string $fieldVariable): ExtraField
    {
        $field = $this->extraFieldRepo->findByVariable(ExtraField::USER_FIELD_TYPE, $fieldVariable);

        if (null !== $field) {
            return $field;
        }

        if (!isset(self::FIELD_LABELS[$fieldVariable])) {
            // Fail closed: without the field no login can be bound to its account.
            throw new AuthenticationException(\sprintf('The user extra field "%s" does not exist.', $fieldVariable));
        }

        $field = (new ExtraField())
            ->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ->setVariable($fieldVariable)
            ->setDisplayText(self::FIELD_LABELS[$fieldVariable])
            ->setChangeable(false)
            ->setVisibleToSelf(false)
            ->setVisibleToOthers(false)
            ->setFilter(false)
        ;

        $this->entityManager->persist($field);
        $this->entityManager->flush();

        return $field;
    }
}
