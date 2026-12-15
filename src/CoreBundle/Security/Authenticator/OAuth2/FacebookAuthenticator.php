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

        $user = $this->federatedIdentityHelper->resolve(
            UserAuthSource::FACEBOOK,
            FederatedIdentityHelper::FIELD_FACEBOOK_ID,
            $subject,
            $this->userRepository->findOneBy(['email' => $resourceOwner->getEmail()])
        );

        $isNewUser = null === $user;

        if ($isNewUser) {
            $user = (new User())
                ->setCreatorId($this->userRepository->getRootUser()->getId())
                ->setPlainPassword(bin2hex(random_bytes(32)))
            ;
        }

        $user
            ->setFirstname($resourceOwner->getFirstName())
            ->setLastname($resourceOwner->getLastName())
            // ->setLocale($resourceOwner->getLocale())
            ->setEmail($resourceOwner->getEmail())
            ->setUsername($this->changeToValidChamiloLogin($resourceOwner->getEmail()))
            ->setStatus(STUDENT)
            ->setRoleFromStatus(STUDENT)
        ;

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

    private function changeToValidChamiloLogin(string $email): string
    {
        return $this->slugify->slugify($email);
    }

    protected function getCustomBadge(): ?BadgeInterface
    {
        return new OAuth2Badge(UserAuthSource::FACEBOOK);
    }
}
