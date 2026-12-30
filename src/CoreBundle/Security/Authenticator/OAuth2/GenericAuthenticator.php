<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Badge\OAuth2Badge;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Tool\ArrayAccessorTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;
use UnexpectedValueException;

class GenericAuthenticator extends AbstractAuthenticator
{
    use ArrayAccessorTrait;

    public const EXTRA_FIELD_OAUTH2_ID = 'oauth2_id';

    protected string $providerName = 'generic';

    public function __construct(
        ClientRegistry $clientRegistry,
        RouterInterface $router,
        UserRepository $userRepository,
        AuthenticationConfigHelper $authenticationConfigHelper,
        AccessUrlHelper $urlHelper,
        EntityManagerInterface $entityManager,
        protected readonly AccessUrlRepository $accessUrlRepository,
    ) {
        parent::__construct(
            $clientRegistry,
            $router,
            $userRepository,
            $authenticationConfigHelper,
            $urlHelper,
            $entityManager,
        );
    }

    public function supports(Request $request): ?bool
    {
        return 'chamilo.oauth2_generic_check' === $request->attributes->get('_route');
    }

    protected function userLoader(AccessToken $accessToken): User
    {
        $providerParams = $this->authenticationConfigHelper->getOAuthProviderConfig('generic');

        /** @var GenericResourceOwner $resourceOwner */
        $resourceOwner = $this->client->fetchUserFromToken($accessToken);
        $resourceOwnerData = $resourceOwner->toArray();
        $resourceOwnerId = $resourceOwner->getId();

        if (empty($resourceOwnerId)) {
            throw new UnexpectedValueException('Value for the resource owner identifier not found at the configured key');
        }

        $resourceOwnerId = (string) $resourceOwnerId;

        $user = $this->federatedIdentityHelper->findBoundUser(self::EXTRA_FIELD_OAUTH2_ID, $resourceOwnerId);

        if (null !== $user) {
            // The provider may give back an access URL that it removed before.
            if ($providerParams['allow_update_user_info']) {
                $this->updateUrls($user, $resourceOwnerData, $providerParams);
            }

            $this->federatedIdentityHelper->assertMayLogIn($user, UserAuthSource::OAUTH2);

            if ($providerParams['allow_update_user_info']) {
                $this->saveUserInfo($user, $resourceOwnerData, $providerParams, false);
            }

            return $user;
        }

        $username = $this->getValueByKey(
            $resourceOwnerData,
            $providerParams['resource_owner_username_field'],
            "oauth2user_$resourceOwnerId"
        );

        $claimMatch = $this->userRepository->findOneBy(['username' => $username]);

        // The username is a token-asserted claim. The admin may declare this provider's
        // usernames trustworthy, to link an account of the current URL that is not a
        // password account. Otherwise only an account already enrolled in this provider is linked.
        $mayMatchByUsername = (bool) ($providerParams['allow_existing_user_match_by_username'] ?? false);

        if (null !== $claimMatch
            && $mayMatchByUsername
            && !$claimMatch->hasAuthSourceByAuthentication(UserAuthSource::PLATFORM)
            && null === $this->federatedIdentityHelper->getStoredSubject($claimMatch, self::EXTRA_FIELD_OAUTH2_ID)
            && $this->federatedIdentityHelper->belongsToCurrentUrl($claimMatch)
        ) {
            $user = $claimMatch;
            $user->addAuthSourceByAuthentication(UserAuthSource::OAUTH2, $this->accessUrlHelper->getCurrent());
            $this->federatedIdentityHelper->bind($user, self::EXTRA_FIELD_OAUTH2_ID, $resourceOwnerId);
        } else {
            $user = $this->federatedIdentityHelper->resolve(
                UserAuthSource::OAUTH2,
                self::EXTRA_FIELD_OAUTH2_ID,
                $resourceOwnerId,
                $claimMatch
            );
        }

        $isNewUser = null === $user;

        if ($isNewUser) {
            if (!$providerParams['allow_create_new_users']) {
                throw new AuthenticationException('This user doesn\'t have an account yet and auto-provisioning is not enabled. Please contact this portal administration team to request access.');
            }

            // set default values, real values are set in self::updateUserInfo method
            $user = (new User())
                ->setFirstname('OAuth2 User default firstname')
                ->setLastname('OAuth2 User default firstname')
                ->setEmail('oauth2user_'.$resourceOwnerId.'@'.(gethostname() ?: 'localhost'))
                ->setUsername($username)
                ->setPlainPassword(bin2hex(random_bytes(32)))
                ->setStatus(STUDENT)
                ->setCreatorId($this->userRepository->getRootUser()->getId())
            ;
        }

        $this->saveUserInfo($user, $resourceOwnerData, $providerParams, $isNewUser);

        if ($isNewUser) {
            $this->federatedIdentityHelper->bind($user, self::EXTRA_FIELD_OAUTH2_ID, $resourceOwnerId);
        }

        $this->updateUrls($user, $resourceOwnerData, $providerParams);

        return $user;
    }

    /**
     * Set user information from the resource owner's data or the user itself.
     */
    public function saveUserInfo(User $user, array $resourceOwnerData, array $providerParams, bool $isNewUser): void
    {
        $status = $this->getUserStatus($resourceOwnerData, $user->getStatus(), $providerParams);

        $user
            ->setFirstname(
                $this->getValueByKey(
                    $resourceOwnerData,
                    $providerParams['resource_owner_firstname_field'],
                    $user->getFirstname()
                )
            )
            ->setLastname(
                $this->getValueByKey(
                    $resourceOwnerData,
                    $providerParams['resource_owner_lastname_field'],
                    $user->getLastname()
                )
            )
            ->setUsername(
                $this->getValueByKey(
                    $resourceOwnerData,
                    $providerParams['resource_owner_username_field'],
                    $user->getUsername()
                )
            )
            ->setEmail(
                $this->getValueByKey(
                    $resourceOwnerData,
                    $providerParams['resource_owner_email_field'],
                    $user->getEmail()
                )
            )
            ->setStatus($status)
            ->setRoleFromStatus($status)
        ;

        // access_url_rel_user and user_auth_source decide where an existing account may
        // log in: only a new account gets them, on the current URL.
        if ($isNewUser) {
            $user->addAuthSourceByAuthentication(UserAuthSource::OAUTH2, $this->accessUrlHelper->getCurrent());
        }

        $this->userRepository->updateUser($user);

        if ($isNewUser) {
            $this->accessUrlHelper->getCurrent()->addUser($user);
        }

        $this->entityManager->flush();
    }

    private function getUserStatus(array $resourceOwnerData, int $defaultStatus, array $providerParams): int
    {
        $status = $this->getValueByKey(
            $resourceOwnerData,
            $providerParams['resource_owner_status_field'],
            $defaultStatus
        );

        $responseStatus = [];

        if ($teacherStatus = $providerParams['resource_owner_teacher_status_field']) {
            $responseStatus[COURSEMANAGER] = $teacherStatus;
        }

        if ($sessAdminStatus = $providerParams['resource_owner_sessadmin_status_field']) {
            $responseStatus[SESSIONADMIN] = $sessAdminStatus;
        }

        if ($drhStatus = $providerParams['resource_owner_hr_status_field']) {
            $responseStatus[DRH] = $drhStatus;
        }

        if ($studentStatus = $providerParams['resource_owner_student_status_field']) {
            $responseStatus[STUDENT] = $studentStatus;
        }

        if ($anonStatus = $providerParams['resource_owner_anon_status_field']) {
            $responseStatus[ANONYMOUS] = $anonStatus;
        }

        $map = array_flip($responseStatus);

        return $map[$status] ?? $status;
    }

    private function updateUrls(User $user, array $resourceOwnerData, array $providerParams): void
    {
        if (!($urlsField = $providerParams['resource_owner_urls_field'])) {
            return;
        }

        $availableUrls = [];

        $urls = $this->accessUrlRepository->findAll();

        /** @var AccessUrl $existingUrl */
        foreach ($urls as $existingUrl) {
            $availableUrls[(string) $existingUrl->getId()] = $existingUrl->getId();
            $availableUrls[$existingUrl->getUrl()] = $existingUrl->getId();
        }

        $allowedUrlIds = [];

        foreach ($this->getValueByKey($resourceOwnerData, $urlsField) as $value) {
            if (\array_key_exists($value, $availableUrls)) {
                $allowedUrlIds[] = $availableUrls[$value];
            } else {
                $newValue = ('/' === $value[-1]) ? substr($value, 0, -1) : $value.'/';

                if (\array_key_exists($newValue, $availableUrls)) {
                    $allowedUrlIds[] = $availableUrls[$newValue];
                }
            }
        }

        $grantedUrlIds = [];

        foreach ($this->accessUrlRepository->findByUser($user) as $grantedUrl) {
            $grantedUrlIds[] = $grantedUrl->getId();
        }

        $urlRelUserRepo = $this->entityManager->getRepository(AccessUrlRelUser::class);

        foreach (array_diff($grantedUrlIds, $allowedUrlIds) as $extraUrlId) {
            $urlRelUser = $urlRelUserRepo->findOneBy(['user' => $user, 'url' => $extraUrlId]);

            if ($urlRelUser) {
                $this->entityManager->remove($urlRelUser);
            }
        }

        $this->entityManager->flush();

        foreach (array_diff($allowedUrlIds, $grantedUrlIds) as $missingUrlId) {
            /** @var AccessUrl $missingUrl */
            $missingUrl = $this->accessUrlRepository->find($missingUrlId);
            $missingUrl->addUser($user);
        }

        // The login also needs the method on each URL that the provider gives.
        foreach ($urls as $existingUrl) {
            if (\in_array($existingUrl->getId(), $allowedUrlIds, true)) {
                $user->addAuthSourceByAuthentication(UserAuthSource::OAUTH2, $existingUrl);
            }
        }

        $this->entityManager->flush();
    }

    protected function getCustomBadge(): ?BadgeInterface
    {
        return new OAuth2Badge(UserAuthSource::OAUTH2);
    }
}
