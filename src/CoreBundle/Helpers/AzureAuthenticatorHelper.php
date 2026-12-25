<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Exception;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

readonly class AzureAuthenticatorHelper
{
    public const EXTRA_FIELD_ORGANISATION_EMAIL = 'organisationemail';
    public const EXTRA_FIELD_AZURE_ID = 'azure_id';
    public const EXTRA_FIELD_AZURE_UID = 'azure_uid';

    public const QUERY_USER_FIELDS = [
        'givenName',
        'surname',
        'mail',
        'userPrincipalName',
        'businessPhones',
        'mobilePhone',
        'accountEnabled',
        'mailNickname',
        'id',
        'preferredLanguage',
    ];
    public const QUERY_GROUP_FIELDS = [
        'id',
        'displayName',
        'description',
    ];

    public const QUERY_GROUP_MEMBERS_FIELDS = [
        'mail',
        'mailNickname',
        'id',
    ];

    private const NOT_LINKED_MESSAGE = 'This account is not linked to this login method. Please contact the portal administrators.';

    protected array $providerParams;

    public function __construct(
        private ExtraFieldValuesRepository $extraFieldValuesRepo,
        private ExtraFieldRepository $extraFieldRepo,
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
        private AccessUrlHelper $accessUrlHelper,
        private LanguageHelper $languageHelper,
        AuthenticationConfigHelper $configHelper,
    ) {
        $this->providerParams = $configHelper->getOAuthProviderConfig('azure');
    }

    /**
     * @throws NonUniqueResultException
     * @throws Exception
     */
    public function registerUser(array $azureUserInfo): User
    {
        if (empty($azureUserInfo)) {
            throw new BadRequestHttpException('User info not found.');
        }

        [
            $firstName,
            $lastName,
            $username,
            $email,
            $phone,
            $authSource,
            $active,
            $extra,
            $preferredLanguage,
        ] = $this->formatUserData($azureUserInfo);

        $existingUser = $this->getUserByVerificationOrder($azureUserInfo);

        // One object id belongs to one account, and an e-mail or a mailNickname can be given
        // to a new person: they do not reach an account that holds another object id.
        $otherHolders = array_diff(
            $this->getActiveAzureUidHolderIds((string) $azureUserInfo['id']),
            [(int) $existingUser?->getId()]
        );
        $storedUid = null === $existingUser ? null : $this->getStoredAzureUid($existingUser);

        if ([] !== $otherHolders || (null !== $storedUid && (string) $azureUserInfo['id'] !== $storedUid)) {
            throw new CustomUserMessageAuthenticationException(self::NOT_LINKED_MESSAGE);
        }

        $existingLanguage = '';
        if (null === $existingUser) {
            if (!$this->providerParams['provisioning']) {
                throw new Exception(\sprintf('User not found when checking the extra fields from %s or %s or %s.', $azureUserInfo['mail'], $azureUserInfo['mailNickname'], $azureUserInfo['id']));
            }

            $user = (new User())
                ->setCreatorId($this->userRepository->getRootUser()->getId())
            ;
        } else {
            $user = $existingUser;

            // access_url_rel_user decides where an account may log in. Checked before any
            // write: an existing account gets the Azure method only on a URL it belongs to.
            $currentUrl = $this->accessUrlHelper->getCurrent();
            if (!$this->belongsToUrl($user, $currentUrl)) {
                throw new CustomUserMessageAuthenticationException(self::NOT_LINKED_MESSAGE);
            }

            $user->addAuthSourceByAuthentication(UserAuthSource::AZURE, $currentUrl);

            if (!$this->providerParams['update_users']) {
                $this->entityManager->flush();

                // Bind the object id, so later logins resolve by it.
                if (null === $this->getStoredAzureUid($user)) {
                    $this->bindAzureUid($user, (string) $azureUserInfo['id']);
                }

                return $user;
            }
            // Get existing language config to avoid blanking
            $existingLanguage = $user->getLocale();
        }

        $user
            ->setFirstname($firstName)
            ->setLastname($lastName)
            ->setEmail($email)
            ->setUsername($username)
            ->setStatus(STUDENT)
            ->setPhone($phone)
            ->setActive($active)
            ->setRoleFromStatus(STUDENT)
        ;

        if (null === $existingUser) {
            $user
                ->setPlainPassword(bin2hex(random_bytes(32)))
                ->addAuthSourceByAuthentication($authSource, $this->accessUrlHelper->getCurrent())
            ;
        }

        if ($preferredLanguage) {
            // If the language was set in the EntraID input, use it
            $user->setLocale($preferredLanguage);
        } elseif (!empty($existingLanguage)) {
            // If no language was set by EntraID *and* we already had the user
            // with a language set, use that one
            $user->setLocale($existingLanguage);
        }

        $this->userRepository->updateUser($user);

        if (null === $existingUser) {
            $this->accessUrlHelper->getCurrent()->addUser($user);
        }

        $this->entityManager->flush();

        $this->extraFieldValuesRepo->updateItemData(
            $this->getOrganizationEmailField(),
            $user,
            $extra['extra_'.self::EXTRA_FIELD_ORGANISATION_EMAIL]
        );

        $this->extraFieldValuesRepo->updateItemData(
            $this->getAzureIdField(),
            $user,
            $extra['extra_'.self::EXTRA_FIELD_AZURE_ID]
        );

        $this->extraFieldValuesRepo->updateItemData(
            $this->getAzureUidField(),
            $user,
            $extra['extra_'.self::EXTRA_FIELD_AZURE_UID]
        );

        return $user;
    }

    private function getOrganizationEmailField(): ExtraField
    {
        return $this->extraFieldRepo->findByVariable(
            ExtraField::USER_FIELD_TYPE,
            self::EXTRA_FIELD_ORGANISATION_EMAIL
        );
    }

    private function getAzureIdField(): ExtraField
    {
        return $this->extraFieldRepo->findByVariable(
            ExtraField::USER_FIELD_TYPE,
            self::EXTRA_FIELD_AZURE_ID
        );
    }

    private function getAzureUidField(): ExtraField
    {
        return $this->extraFieldRepo->findByVariable(
            ExtraField::USER_FIELD_TYPE,
            self::EXTRA_FIELD_AZURE_UID
        );
    }

    public function getUserByVerificationOrder(array $azureUserData): ?User
    {
        $selectedOrder = $this->getExistingUserVerificationOrder();

        // The email (organisationemail) and mailNickname are token-asserted and only
        // trustworthy inside a single, configured tenant, whose directory the customer
        // controls. In multi-tenant mode a foreign tenant can assert a victim's address
        // (nOAuth), so identity may then be resolved only by the immutable object id.
        $singleTenant = $this->isSingleTenant();
        if (!$singleTenant) {
            $selectedOrder = array_values(array_filter($selectedOrder, fn (int $position): bool => 3 === $position));
        }

        return $this->matchUserByOrder($azureUserData, $selectedOrder, $singleTenant);
    }

    /**
     * Resolves the account the way identity matching worked before the object id became
     * decisive, so an administrator can store the azure_uid that older accounts never got.
     * It ignores the tenant restriction on purpose and must never run on a login: only the
     * backfill command may call it, where the claims come from the directory listing
     * instead of an attacker-controlled token.
     */
    public function findUserByMutableClaimsForBackfill(array $azureUserData): ?User
    {
        return $this->matchUserByOrder($azureUserData, $this->getExistingUserVerificationOrder(), true);
    }

    public function getStoredAzureUid(User $user): ?string
    {
        $value = $this->extraFieldValuesRepo
            ->getValueByVariableAndItem(self::EXTRA_FIELD_AZURE_UID, (int) $user->getId(), ExtraField::USER_FIELD_TYPE)
            ?->getFieldValue()
        ;

        // The administration forms store an empty string when the field has no value.
        return null === $value || '' === $value ? null : $value;
    }

    /**
     * Ids of every account that holds the object id, soft-deleted ones included.
     *
     * @return array<int, int>
     */
    public function getAzureUidHolderIds(string $azureUid): array
    {
        /** @var array<ExtraFieldValues> $values */
        $values = $this->extraFieldValuesRepo->findByVariableAndValue($this->getAzureUidField(), $azureUid, all: true) ?? [];

        return array_map(static fn (ExtraFieldValues $value): int => (int) $value->getItemId(), $values);
    }

    public function bindAzureUid(User $user, string $azureUid): void
    {
        $this->extraFieldValuesRepo->updateItemData($this->getAzureUidField(), $user, $azureUid);
    }

    /**
     * @return array<int, int>
     */
    private function getActiveAzureUidHolderIds(string $azureUid): array
    {
        return array_filter(
            $this->getAzureUidHolderIds($azureUid),
            function (int $userId): bool {
                $user = $this->userRepository->find($userId);

                return null !== $user && User::SOFT_DELETED !== $user->getActive();
            }
        );
    }

    /**
     * @param array<int, int> $selectedOrder
     */
    private function matchUserByOrder(array $azureUserData, array $selectedOrder, bool $allowClaimFallback): ?User
    {
        $organisationEmailField = $this->getOrganizationEmailField();
        $azureIdField = $this->getAzureIdField();
        $azureUidField = $this->getAzureUidField();

        /** @var array<int, array<ExtraFieldValues>> $positionsAndFields */
        $positionsAndFields = [
            1 => $this->extraFieldValuesRepo->findByVariableAndValue($organisationEmailField, $azureUserData['mail'], all: true),
            2 => $this->extraFieldValuesRepo->findByVariableAndValue($azureIdField, $azureUserData['mailNickname'], all: true),
            3 => $this->extraFieldValuesRepo->findByVariableAndValue($azureUidField, $azureUserData['id'], all: true),
        ];

        foreach ($selectedOrder as $position) {
            if (!empty($positionsAndFields[$position])) {
                $user = $this->findActiveUserFromExtraFieldValues($positionsAndFields[$position]);

                if (null !== $user) {
                    return $user;
                }
            }
        }

        // The email fallback matches by a token-asserted claim, so it is likewise restricted
        // to a single configured tenant.
        if (!$allowClaimFallback) {
            return null;
        }

        $email = $azureUserData['mail'] ?? null;

        return $email ? $this->userRepository->findOneBy(['email' => $email]) : null;
    }

    /**
     * Whether the Azure app is pinned to one tenant. A specific tenant (GUID or verified
     * domain) means the directory is the customer's own; the multi-tenant endpoints
     * (common / organizations / consumers) or an empty value accept foreign tenants.
     */
    public function isSingleTenant(): bool
    {
        $multiTenant = ['common', 'organizations', 'consumers'];
        $tenant = strtolower(trim((string) ($this->providerParams['tenant'] ?? '')));

        if ('' === $tenant || \in_array($tenant, $multiTenant, true)) {
            return false;
        }

        // A custom login URL or authorize path can still name a multi-tenant endpoint.
        foreach (['url_login', 'path_authorize'] as $key) {
            $segments = explode('/', strtolower((string) ($this->providerParams[$key] ?? '')));

            if ([] !== array_intersect($segments, $multiTenant)) {
                return false;
            }
        }

        return true;
    }

    private function belongsToUrl(User $user, AccessUrl $url): bool
    {
        return $user->getPortals()->exists(
            static fn (int $key, AccessUrlRelUser $relation): bool => $relation->getUrl()?->getId() === $url->getId()
        );
    }

    public function getExistingUserVerificationOrder(): array
    {
        $defaultOrder = [1, 2, 3];

        $selectedOrder = array_filter(
            array_map(
                'trim',
                explode(',', $this->providerParams['existing_user_verification_order'])
            )
        );

        $selectedOrder = array_map('intval', $selectedOrder);
        $selectedOrder = array_filter(
            $selectedOrder,
            fn ($position): bool => \in_array($position, $defaultOrder)
        );

        if ($selectedOrder) {
            return $selectedOrder;
        }

        return $defaultOrder;
    }

    private function formatUserData(array $azureUserData): array
    {
        $phone = null;

        if (isset($azureUserData['telephoneNumber'])) {
            $phone = $azureUserData['telephoneNumber'];
        } elseif (isset($azureUserData['businessPhones'][0])) {
            $phone = $azureUserData['businessPhones'][0];
        } elseif (isset($azureUserData['mobilePhone'])) {
            $phone = $azureUserData['mobilePhone'];
        }

        $preferredLanguage = $azureUserData['preferredLanguage'] ?? null;

        if (null !== $preferredLanguage) {
            $lang = $this->languageHelper->findBestAvailableMatch($preferredLanguage);
            $preferredLanguage = $lang?->getIsocode() ?? $this->languageHelper->getPlatformDefaultIso();
        }

        // If the option is set to create users, create it
        $firstName = $azureUserData['givenName'];
        $lastName = $azureUserData['surname'];
        $email = $azureUserData['mail'];
        $username = $azureUserData['userPrincipalName'];
        $authSource = UserAuthSource::AZURE;
        $active = ($azureUserData['accountEnabled'] ? 1 : 0);
        $extra = [
            'extra_'.self::EXTRA_FIELD_ORGANISATION_EMAIL => $azureUserData['mail'],
            'extra_'.self::EXTRA_FIELD_AZURE_ID => $azureUserData['mailNickname'],
            'extra_'.self::EXTRA_FIELD_AZURE_UID => $azureUserData['id'],
        ];

        return [
            $firstName,
            $lastName,
            $username,
            $email,
            $phone,
            $authSource,
            $active,
            $extra,
            $preferredLanguage,
        ];
    }

    /**
     * The keys are the user roles, as defined for the group_ip parameter in the authentication.yaml file for Azure.
     *
     * @return array<string, callable>
     */
    public function getUpdateActionByRole(): array
    {
        return [
            'admin' => function (User $user): void {
                $user
                    ->setStatus(COURSEMANAGER)
                    ->addUserAsAdmin()
                    ->setRoleFromStatus(COURSEMANAGER)
                ;
            },
            'session_admin' => function (User $user): void {
                $user
                    ->setStatus(SESSIONADMIN)
                    ->setRoleFromStatus(SESSIONADMIN)
                ;

                if ($user->getAdmin()) {
                    $user->removeUserAsAdmin();
                }
            },
            'teacher' => function (User $user): void {
                $user
                    ->setStatus(COURSEMANAGER)
                    ->setRoleFromStatus(COURSEMANAGER)
                ;

                if ($user->getAdmin()) {
                    $user->removeUserAsAdmin();
                }
            },
        ];
    }

    /**
     * @param array<ExtraFieldValues> $extraFieldValues
     */
    private function findActiveUserFromExtraFieldValues(array $extraFieldValues): ?User
    {
        foreach ($extraFieldValues as $extraFieldValue) {
            $user = $this->userRepository->find($extraFieldValue->getItemId());

            if (null !== $user && User::SOFT_DELETED !== $user->getActive()) {
                return $user;
            }
        }

        return null;
    }
}
