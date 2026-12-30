<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator\Ldap;

use Chamilo\CoreBundle\Controller\SecurityController;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\Ldap\Security\LdapBadge;
use Symfony\Component\Ldap\Security\LdapUser;
use Symfony\Component\Ldap\Security\LdapUserProvider;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Based on Symfony\Component\Ldap\Security\LdapAuthenticator.
 */
class LdapAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    private LdapBadge $ldapBadge;
    private LdapUserProvider $userProvider;

    private array $dataCorrespondence = [];

    private bool $isEnabled = false;

    private bool $synchUserRoleOnUpdate = true;

    public function __construct(
        protected readonly AuthenticationConfigHelper $authConfigHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserRepository $userRepo,
        private readonly EntityManagerInterface $entityManager,
        private readonly SecurityController $securityController,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TranslatorInterface $translator,
        private readonly ExtraFieldRepository $extraFieldRepo,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepo,
        #[Autowire(service: 'limiter.two_factor_challenge')]
        private readonly RateLimiterFactory $totpLimiter,
        Ldap $ldap,
    ) {
        $ldapConfig = $this->authConfigHelper->getLdapConfig();

        if (!$ldapConfig['enabled']) {
            return;
        }

        $this->isEnabled = true;

        $dnString = $ldapConfig['dn_string'] ?? '{user_identifier}';
        $searchDn = $ldapConfig['search_dn'] ?? '';
        $searchPassword = $ldapConfig['search_password'] ?? '';
        $queryString = $ldapConfig['query_string'] ?? null;
        $objectClass = $ldapConfig['object_class'] ?? 'inetOrgPerson';
        $uidKey = $ldapConfig['uid_key'] ?? 'uid';

        $this->dataCorrespondence = array_filter($ldapConfig['data_correspondence']) ?: [];
        $this->synchUserRoleOnUpdate = (bool) ($ldapConfig['synch_user_role_on_update'] ?? true);

        if (null !== $ldapConfig['password_attribute']) {
            $dataCorrespondence = array_values($this->dataCorrespondence + [$ldapConfig['password_attribute']]);
        } else {
            $dataCorrespondence = array_values($this->dataCorrespondence);
        }

        // Always use the queryString approach (search for actual DN, then bind) unless the admin
        // has explicitly set query_string in config. Templating the bind DN via dn_string fails on
        // AD because the real DN is CN=...,OU=... which cannot be guessed from a uid/sAMAccountName.
        // CheckLdapCredentialsListener: binds as service account → searches with queryString →
        // gets real DN from entry → binds as user. This requires search_dn + search_password.
        if (null === $queryString) {
            $queryString = '(&(objectClass='.$objectClass.')('.$uidKey.'={user_identifier}))';
            $dnString = $ldapConfig['base_dn'];
        }

        $this->ldapBadge = new LdapBadge(Ldap::class, $dnString, $searchDn, $searchPassword, $queryString);

        // The login lookup only needs to find the user by uid — no extra filter restrictions.
        // The config "filter" (e.g. bitwise userAccountControl OID, memberOf...) applies only
        // to listing and sync (LdapAuthenticatorHelper / LdapSyncUsersCommand).
        // Applying it here too causes ldap_search() to fail with AD's extensible-match OIDs,
        // and is also unnecessary: a disabled AD account fails at the ldap_bind() step anyway.
        $providerFilter = '(&(objectClass='.$objectClass.')({uid_key}={user_identifier}))';

        $this->userProvider = new LdapUserProvider(
            $ldap,
            $ldapConfig['base_dn'],
            $searchDn ?: '',
            $searchPassword ?: null,
            ['ROLE_STUDENT'],
            $ldapConfig['uid_key'] ?? null,
            $providerFilter,
            $ldapConfig['password_attribute'] ?? null,
            [],
        );
    }

    public function supports(Request $request): ?bool
    {
        if (
            !str_contains($request->getRequestFormat() ?? '', 'json')
            && !str_contains($request->getContentTypeFormat() ?? '', 'json')
        ) {
            return false;
        }

        return 'login_ldap_check' === $request->attributes->get('_route')
            && $request->isMethod('POST');
    }

    public function authenticate(Request $request): Passport
    {
        try {
            if (!$this->isEnabled) {
                throw new BadRequestHttpException('Authentication method not enabled.');
            }

            if (!\extension_loaded('ldap')) {
                throw new BadRequestHttpException('LDAP authentication is unavailable.');
            }

            $data = json_decode($request->getContent());

            if (!$data instanceof stdClass) {
                throw new BadRequestHttpException('Invalid JSON.');
            }

            $credentials = $this->getCredentials($data);
        } catch (BadRequestHttpException $e) {
            $request->setRequestFormat('json');

            throw $e;
        }

        $userBadge = new UserBadge($credentials['username'], $this->userProvider->loadUserByIdentifier(...));

        $passport = new Passport(
            $userBadge,
            new PasswordCredentials($credentials['password']),
            [new RememberMeBadge((array) $data)]
        );
        // $passport->addBadge(new PasswordUpgradeBadge($credentials['password'], $this->userProvider));
        $passport->addBadge($this->ldapBadge);

        return $passport;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return $this->securityController->loginJson(
            $request,
            $this->tokenStorage,
            $this->translator,
            $this->totpLimiter
        );
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $errorMessage = strtr($exception->getMessageKey(), $exception->getMessageData());

        return new JsonResponse(['error' => $errorMessage], Response::HTTP_UNAUTHORIZED);
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        /** @var LdapUser $ldapUser */
        $ldapUser = $passport->getUser();

        $user = $this->createUser($ldapUser);

        return new UsernamePasswordToken(
            $user,
            $firewallName,
            $user->getRoles()
        );
    }

    private function getCredentials(stdClass $data): array
    {
        $credentials = [];

        try {
            $credentials['username'] = $data->username;

            if (!\is_string($credentials['username'])) {
                throw new BadRequestHttpException(\sprintf('The key "%s" must be a string.', 'username'));
            }
        } catch (AccessException $e) {
            throw new BadRequestHttpException(\sprintf('The key "%s" must be provided.', 'username'), $e);
        }

        try {
            $credentials['password'] = $data->password;
            $data->password = null;

            if (!\is_string($credentials['password'])) {
                throw new BadRequestHttpException(\sprintf('The key "%s" must be a string.', 'password'));
            }
        } catch (AccessException $e) {
            throw new BadRequestHttpException(\sprintf('The key "%s" must be provided.', 'password'), $e);
        }

        if ('' === $credentials['username'] || '' === $credentials['password']) {
            trigger_deprecation('symfony/security', '6.2', 'Passing an empty string as username or password parameter is deprecated.');
        }

        return $credentials;
    }

    /**
     * An administrative expected ID of zero permits creation only; a positive ID permits refreshing that exact account.
     * Authentication and session import keep their existing behavior when it is null.
     */
    public function createUser(LdapUser $ldapUser, bool $newLearnerOnly = false, ?int $administrativeExpectedId = null): User
    {
        $currentAccessUrl = $this->accessUrlHelper->getCurrent();

        $user = $this->userRepo->findOneBy(['username' => $ldapUser->getUserIdentifier()]);
        $isNew = null === $user;
        if ($newLearnerOnly && (!$isNew || $this->userRepo->findOneBy(['usernameCanonical' => $this->userRepo->canonicalize($ldapUser->getUserIdentifier())]))) {
            throw new InvalidArgumentException('Invalid LDAP learner selection.');
        }

        if (null !== $administrativeExpectedId) {
            $matches = $this->userRepo->findBy(['usernameCanonical' => $this->userRepo->canonicalize($ldapUser->getUserIdentifier())], null, 2);
            if (null === $currentAccessUrl || (0 === $administrativeExpectedId && (!$isNew || [] !== $matches))
                || (0 !== $administrativeExpectedId && (1 !== \count($matches) || !$user || $user->getId() !== $administrativeExpectedId
                    || $matches[0]->getId() !== $administrativeExpectedId || $user->getUsername() !== $ldapUser->getUserIdentifier()
                    || !$this->canRefreshAdministrativeUser($user, $currentAccessUrl)))
                || !$this->canImportAdministrativeEntry($ldapUser->getEntry(), $user)) {
                throw new InvalidArgumentException('Invalid LDAP user selection.');
            }
        }

        if (!$user) {
            $user = (new User())
                ->setCreatorId($this->userRepo->getRootUser()->getId())
                ->addAuthSourceByAuthentication(UserAuthSource::LDAP, $currentAccessUrl)
            ;
        }

        $ldapEntry = $ldapUser->getEntry();

        $fields = ['firstname', 'lastname', 'email', 'active', 'role', 'locale', 'phone'];

        foreach ($fields as $key) {
            if (isset($this->dataCorrespondence[$key]) && $fieldKey = $this->dataCorrespondence[$key]) {
                $fieldKey = (string) $fieldKey;
                $value = str_starts_with($fieldKey, '=')
                    ? substr($fieldKey, 1)
                    : ($ldapEntry->getAttribute($fieldKey) ?? [])[0] ?? '';
                if ('role' === $key) {
                    if ($isNew || $this->synchUserRoleOnUpdate) {
                        $role = self::resolveMappedRole($fieldKey, $ldapEntry);
                        if (null !== $role) {
                            $user->setRoles([$role]);
                        } elseif ($isNew) {
                            $user->setRoles($ldapUser->getRoles());
                        }
                    }
                } else {
                    $this->setUserField($user, $key, $value);
                }
            } elseif ('firstname' === $key || 'lastname' === $key || 'email' === $key) {
                $this->setUserField($user, $key, '');
            } elseif ('role' === $key) {
                if ($isNew || $this->synchUserRoleOnUpdate) {
                    $user->setRoles($ldapUser->getRoles());
                }
            }
        }

        if ($newLearnerOnly && (!$user->isActive() || !$user->isStudent() || [] !== array_diff($user->getRoles(), ['ROLE_STUDENT', 'ROLE_USER']))) {
            throw new InvalidArgumentException('Invalid LDAP learner selection.');
        }
        if (null !== $administrativeExpectedId && (!$this->hasAdministrativeImportRole($user) || !\in_array($user->getActive(), [0, 1], true))) {
            throw new InvalidArgumentException('Invalid LDAP user selection.');
        }
        $user->setUsername($ldapUser->getUserIdentifier());
        if (null !== $administrativeExpectedId && !$isNew) {
            // setPlainPassword(null) clears the stored password hash. Preserve it on administrative refresh.
            $user->eraseCredentials();
        } else {
            $password = $newLearnerOnly || null !== $administrativeExpectedId
                ? bin2hex(random_bytes(32))
                : $ldapUser->getPassword();
            $user->setPlainPassword($password);
        }

        $this->userRepo->updateUser($user);

        // access_url_rel_user decides where an existing account may log in.
        if ($isNew) {
            $currentAccessUrl->addUser($user);
        }

        $this->entityManager->flush();

        $this->syncExtraFields($user, $ldapEntry);

        return $user;
    }

    /**
     * A value read from the directory may only grant the learner or teacher role, because the owner of the
     * entry may be able to edit it. A "=" value comes from the server configuration and is used as written.
     * Null means that the entry gives no usable role.
     */
    public static function resolveMappedRole(string $mapping, Entry $entry): ?string
    {
        if (str_starts_with($mapping, '=')) {
            return substr($mapping, 1);
        }

        $role = strtoupper(trim((string) (($entry->getAttribute($mapping) ?? [])[0] ?? '')));

        return \in_array($role, ['ROLE_STUDENT', 'ROLE_TEACHER'], true) ? $role : null;
    }

    public function canRefreshAdministrativeUser(User $user, AccessUrl $portal): bool
    {
        $relation = $user->getPortals()->first();

        return 1 === $user->getPortals()->count()
            && $relation instanceof AccessUrlRelUser && $relation->getUrl()?->getId() === $portal->getId()
            && null !== $user->getAuthSourceByAuthentication(UserAuthSource::LDAP, $portal)
            && \in_array($user->getActive(), [0, 1], true)
            && !\in_array($user->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK], true)
            && $this->hasAdministrativeImportRole($user);
    }

    public function canImportAdministrativeEntry(Entry $entry, ?User $existing): bool
    {
        $roleMapping = $this->dataCorrespondence['role'] ?? null;
        if (!$existing || $this->synchUserRoleOnUpdate) {
            $role = $roleMapping
                ? (str_starts_with($roleMapping, '=') ? substr($roleMapping, 1) : ($entry->getAttribute($roleMapping)[0] ?? ''))
                : 'ROLE_STUDENT';
            if (!\in_array(strtoupper(trim($role)), ['ROLE_STUDENT', 'ROLE_TEACHER'], true)) {
                return false;
            }
        }
        $activeMapping = $this->dataCorrespondence['active'] ?? null;
        if ($activeMapping) {
            $active = str_starts_with($activeMapping, '=') ? substr($activeMapping, 1) : ($entry->getAttribute($activeMapping)[0] ?? '');
            if (!\in_array($active, ['0', '1'], true)) {
                return false;
            }
        }

        return true;
    }

    private function hasAdministrativeImportRole(User $user): bool
    {
        return ($user->isStudent() || $user->isTeacher()) && [] === array_diff($user->getRoles(), ['ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_USER']);
    }

    private function syncExtraFields(User $user, Entry $ldapEntry): void
    {
        foreach ($this->dataCorrespondence as $key => $ldapAttr) {
            if (!str_starts_with($key, 'extra_') || '' === (string) $ldapAttr) {
                continue;
            }

            $variable = substr($key, \strlen('extra_'));
            $extraField = $this->extraFieldRepo->findByVariable(ExtraField::USER_FIELD_TYPE, $variable);

            if (null === $extraField) {
                continue;
            }

            $ldapAttrStr = (string) $ldapAttr;
            $value = str_starts_with($ldapAttrStr, '=')
                ? substr($ldapAttrStr, 1)
                : ($ldapEntry->getAttribute($ldapAttrStr) ?? [])[0] ?? null;
            $this->extraFieldValuesRepo->updateItemData($extraField, $user, $value);
        }
    }

    public function isInteractive(): bool
    {
        return true;
    }

    public function getUserProvider(): LdapUserProvider
    {
        return $this->userProvider;
    }

    private function setUserField(User $user, string $key, mixed $value): void
    {
        match ($key) {
            'firstname' => $user->setFirstname($value),
            'lastname' => $user->setLastname($value),
            'email' => $user->setEmail($value),
            'active' => $user->setActive((int) $value),
            'locale' => $user->setLocale($value),
            'phone' => $user->setPhone($value),
        };
    }
}
