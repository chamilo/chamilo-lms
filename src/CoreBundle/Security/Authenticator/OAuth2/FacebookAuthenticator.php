<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Badge\OAuth2Badge;
use Cocur\Slugify\SlugifyInterface;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use League\OAuth2\Client\Provider\FacebookUser;
use League\OAuth2\Client\Token\AccessToken;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;

class FacebookAuthenticator extends AbstractAuthenticator
{
    protected string $providerName = 'facebook';

    public function __construct(
        ClientRegistry $clientRegistry,
        RouterInterface $router,
        UserRepository $userRepository,
        AuthenticationConfigHelper $authenticationConfigHelper,
        AccessUrlHelper $urlHelper,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger,
        protected readonly SlugifyInterface $slugify,
    ) {
        parent::__construct(
            $clientRegistry,
            $router,
            $userRepository,
            $authenticationConfigHelper,
            $urlHelper,
            $entityManager,
            $logger,
        );
    }

    public function supports(Request $request): ?bool
    {
        return 'chamilo.oauth2_facebook_check' === $request->attributes->get('_route');
    }

    protected function userLoader(AccessToken $accessToken): User
    {
        /** @var FacebookUser $resourceOwner */
        $resourceOwner = $this->client->fetchUserFromToken($accessToken);

        $subject = (string) $resourceOwner->getId();
        $email = (string) $resourceOwner->getEmail();

        $user = $this->federatedIdentityHelper->resolve(
            UserAuthSource::FACEBOOK,
            FederatedIdentityHelper::FIELD_FACEBOOK_ID,
            $subject,
            $this->findClaimMatch($email)
        );

        $isNewUser = null === $user;

        if ($isNewUser) {
            // Facebook omits the e-mail if the person refused it or registered with a phone number.
            if ('' === $email) {
                throw new CustomUserMessageAuthenticationException('Facebook did not return an e-mail address, which is required to create an account.');
            }

            // Facebook knows nothing about roles: an existing account keeps its own.
            $user = (new User())
                ->setCreatorId($this->userRepository->getRootUser()->getId())
                ->setPlainPassword(bin2hex(random_bytes(32)))
            ;
            $user->setRoleFromStatus(STUDENT);
        }

        $user
            ->setFirstname($resourceOwner->getFirstName())
            ->setLastname($resourceOwner->getLastName())
            // ->setLocale($resourceOwner->getLocale())
        ;

        if ('' !== $email) {
            $user->setEmail($email);

            // A changed e-mail may give a username that belongs to another account: keep the current one.
            $username = $this->changeToValidChamiloLogin($email);
            $usernameHolder = $this->userRepository->findOneBy(['username' => $username]);

            if (null === $usernameHolder || $usernameHolder === $user) {
                $user->setUsername($username);
            }
        }

        // access_url_rel_user and user_auth_source decide where an existing account may
        // log in: only a new account gets them, on the current URL.
        if ($isNewUser) {
            $user->addAuthSourceByAuthentication(UserAuthSource::FACEBOOK, $this->accessUrlHelper->getCurrent());
        }

        $this->userRepository->updateUser($user);

        if ($isNewUser) {
            $this->accessUrlHelper->getCurrent()->addUser($user);
        }

        $this->entityManager->flush();

        if ($isNewUser) {
            $this->federatedIdentityHelper->bind($user, FederatedIdentityHelper::FIELD_FACEBOOK_ID, $subject);
        }

        return $user;
    }

    /**
     * The e-mail is not unique in Chamilo and Facebook may not return it. Among several
     * accounts with the e-mail, only the one enrolled in Facebook may be linked.
     */
    private function findClaimMatch(string $email): ?User
    {
        if ('' === $email) {
            return null;
        }

        $users = $this->userRepository->findBy(['email' => $email]);

        if (\count($users) <= 1) {
            return $users[0] ?? null;
        }

        $currentUrl = $this->accessUrlHelper->getCurrent();
        $enrolled = array_values(array_filter(
            $users,
            static fn (User $user): bool => \in_array(UserAuthSource::FACEBOOK, $user->getAuthSourcesAuthentications($currentUrl), true)
        ));

        if (\count($enrolled) > 1) {
            throw new CustomUserMessageAuthenticationException('This account is not linked to this login method. Please contact the portal administrators.');
        }

        return $enrolled[0] ?? $users[0];
    }

    private function changeToValidChamiloLogin(string $email): string
    {
        return $this->slugify->slugify($email);
    }

    protected function getCustomBadge(): ?BadgeInterface
    {
        return new OAuth2Badge(UserAuthSource::FACEBOOK);
    }
}
