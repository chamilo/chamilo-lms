<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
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

        $subject = (string) $resourceOwner->getId();
        $username = $resourceOwner->getUsername() ?: $subject;
        $email = (string) $resourceOwner->getEmail();

        $usernameHolder = $this->userRepository->findOneBy(['username' => $username]);
        $claimMatch = $usernameHolder ?: $this->userRepository->findOneBy(['username' => $subject]);

        $user = $this->federatedIdentityHelper->resolve(
            UserAuthSource::KEYCLOAK,
            FederatedIdentityHelper::FIELD_KEYCLOAK_ID,
            $subject,
            $claimMatch
        );

        $isNewUser = null === $user;

        if ($isNewUser) {
            // The e-mail is optional in Keycloak.
            if ('' === $email) {
                throw new CustomUserMessageAuthenticationException('Keycloak did not return an e-mail address, which is required to create an account.');
            }

            // This login reads no roles from Keycloak: an existing account keeps its own.
            $user = (new User())
                ->setCreatorId($this->userRepository->getRootUser()->getId())
                ->setPlainPassword(bin2hex(random_bytes(32)))
            ;
            $user->setRoleFromStatus(STUDENT);
        }

        $user
            ->setFirstname($resourceOwner->getFirstName())
            ->setLastname($resourceOwner->getLastName())
        ;

        if ('' !== $email) {
            $user->setEmail($email);
        }

        // A username renamed at the provider may belong to another account: keep the current one.
        if (null === $usernameHolder || $usernameHolder === $user) {
            $user->setUsername($username);
        }

        // access_url_rel_user and user_auth_source decide where an existing account may
        // log in: only a new account gets them, on the current URL.
        if ($isNewUser) {
            $user->addAuthSourceByAuthentication(UserAuthSource::KEYCLOAK, $this->accessUrlHelper->getCurrent());
        }

        $this->userRepository->updateUser($user);

        if ($isNewUser) {
            $this->accessUrlHelper->getCurrent()->addUser($user);
        }

        $this->entityManager->flush();

        if ($isNewUser) {
            $this->federatedIdentityHelper->bind($user, FederatedIdentityHelper::FIELD_KEYCLOAK_ID, $subject);
        }

        return $user;
    }

    protected function getCustomBadge(): ?BadgeInterface
    {
        return new OAuth2Badge(UserAuthSource::KEYCLOAK);
    }
}
