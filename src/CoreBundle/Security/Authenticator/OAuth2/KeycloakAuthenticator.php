<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Security\Badge\OAuth2Badge;
use League\OAuth2\Client\Token\AccessToken;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;

class KeycloakAuthenticator extends AbstractAuthenticator
{
    protected string $providerName = 'keycloak';

    public function supports(Request $request): ?bool
    {
        return 'chamilo.oauth2_keycloak_check' === $request->attributes->get('_route');
    }

    protected function userLoader(AccessToken $accessToken): User
    {
        /** @var KeycloakResourceOwner $resourceOwner */
        $resourceOwner = $this->client->fetchUserFromToken($accessToken);

        $user = null;

        if ($this->isEmailVerified($resourceOwner->toArray())) {
            $user = $this->findUserByEmail($resourceOwner->getEmail());
        }

        $username = $resourceOwner->getUsername() ?: $resourceOwner->getId();

        if (!$user) {
            if ($this->userRepository->findOneBy(['username' => $username])) {
                throw new CustomUserMessageAuthenticationException('User authentication method not allowed');
            }

            $user = (new User())
                ->setCreatorId($this->userRepository->getRootUser()->getId())
                ->setPlainPassword(bin2hex(random_bytes(32)))
                ->setUsername($username)
            ;
        }

        $user
            ->setFirstname($resourceOwner->getFirstName())
            ->setLastname($resourceOwner->getLastName())
            ->setEmail($resourceOwner->getEmail())
            ->setStatus(STUDENT)
            ->addAuthSourceByAuthentication(
                UserAuthSource::KEYCLOAK,
                $this->accessUrlHelper->getCurrent()
            )
            ->setRoleFromStatus(STUDENT)
        ;

        $this->userRepository->updateUser($user);

        $url = $this->accessUrlHelper->getCurrent();
        $url->addUser($user);

        $this->entityManager->flush();

        return $user;
    }

    protected function getCustomBadge(): ?BadgeInterface
    {
        return new OAuth2Badge(UserAuthSource::KEYCLOAK);
    }
}
