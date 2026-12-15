<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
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

    public function __construct(
        private ExtraFieldRepository $extraFieldRepo,
        private ExtraFieldValuesRepository $extraFieldValuesRepo,
        private UserRepository $userRepository,
        private AccessUrlHelper $accessUrlHelper,
    ) {}

    /**
     * Returns the account to log in, or null when the caller has to create one.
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
            return $boundUser;
        }

        if (null === $claimMatch) {
            return null;
        }

        $enrolled = \in_array(
            $authentication,
            $claimMatch->getAuthSourcesAuthentications($this->accessUrlHelper->getCurrent()),
            true
        );

        if (!$enrolled || null !== $this->getStoredSubject($claimMatch, $fieldVariable)) {
            throw new CustomUserMessageAuthenticationException('This account is not linked to this login method. Please contact the portal administrators.');
        }

        $this->bind($claimMatch, $fieldVariable, $subject);

        return $claimMatch;
    }

    public function findBoundUser(string $fieldVariable, string $subject): ?User
    {
        /** @var array<ExtraFieldValues> $values */
        $values = $this->extraFieldValuesRepo->findByVariableAndValue($this->getField($fieldVariable), $subject, all: true) ?? [];

        foreach ($values as $value) {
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

        return array_map(static fn (ExtraFieldValues $value): int => (int) $value->getItemId(), $values);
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

    private function getField(string $fieldVariable): ExtraField
    {
        $field = $this->extraFieldRepo->findByVariable(ExtraField::USER_FIELD_TYPE, $fieldVariable);

        if (null === $field) {
            // Fail closed: without the field no login can be bound to its account.
            throw new AuthenticationException(\sprintf('The user extra field "%s" does not exist.', $fieldVariable));
        }

        return $field;
    }
}
