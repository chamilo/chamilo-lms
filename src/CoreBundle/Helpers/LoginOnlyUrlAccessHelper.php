<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gives a newly created user access to the login-only URL as well as to the URL they were
 * created on, when registration.on_user_creation_automatically_add_access_to_login_only_url
 * is enabled.
 */
final readonly class LoginOnlyUrlAccessHelper
{
    public function __construct(
        private SettingsManager $settingsManager,
        private AccessUrlRepository $accessUrlRepository,
        private EntityManagerInterface $em,
    ) {}

    public function grantOnCreation(User $user, AccessUrl $creationUrl): void
    {
        if ('true' !== $this->settingsManager->getSetting('registration.on_user_creation_automatically_add_access_to_login_only_url', true)) {
            return;
        }

        $loginUrl = $this->accessUrlRepository->getOnlyLoginAccessUrl();
        if (null === $loginUrl || $loginUrl->getId() === $creationUrl->getId()) {
            return;
        }

        $loginUrl->addUser($user);

        // Logging in checks the authentication methods registered for the URL the user logs
        // in on, so the user gets the ones they have on the URL they were created on.
        foreach ($user->getAuthSourcesAuthentications($creationUrl) as $authentication) {
            $user->addAuthSourceByAuthentication($authentication, $loginUrl);
        }

        $this->em->flush();
    }
}
