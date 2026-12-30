<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * The api firewall's json_login (/api/authentication_token) cannot send a student to the Terms and Conditions page, as
 * SecurityController::loginJson() does, so it gives no token until the student has accepted them there.
 */
final readonly class ApiPasswordLoginTermsListener
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
    ) {}

    public function __invoke(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();

        if (!$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }

        $user = $passport->getUser();

        if (!$user instanceof User
            || !$user->isStudent()
            || 'true' !== $this->settingsManager->getSetting('registration.allow_terms_conditions', true)
            || 'login' !== $this->settingsManager->getSetting('workflows.load_term_conditions_section', true)
            || !$this->hasTermsToShow($user)
        ) {
            return;
        }

        $accepted = $this->entityManager->getRepository(ExtraFieldValues::class)->findLegalAcceptByItemId($user->getId());

        if (!empty($accepted['value'])) {
            [$version, $languageId] = explode(':', (string) $accepted['value']) + [1 => 0];

            if ($version >= $this->entityManager->getRepository(Legal::class)->getLastVersion((int) $languageId)) {
                return;
            }
        }

        throw new CustomUserMessageAuthenticationException('You must accept the Terms and Conditions on the login page before using the API.');
    }

    /**
     * Same condition as the login page: without any content to show, nobody is blocked. The legacy helpers cannot be
     * used here, as the firewall runs before the legacy container is set up.
     */
    private function hasTermsToShow(User $user): bool
    {
        $legalRepository = $this->entityManager->getRepository(Legal::class);
        $isocodes = [$user->getLocale(), (string) $this->settingsManager->getSetting('language.platform_language', true)];

        foreach ($isocodes as $isocode) {
            $language = $this->entityManager->getRepository(Language::class)->findOneBy(['isocode' => $isocode]);
            $languageId = (int) $language?->getId();
            $version = $languageId > 0 ? (int) $legalRepository->getLastVersion($languageId) : 0;
            if ($version <= 0) {
                continue;
            }

            foreach ($legalRepository->findTermsByLanguageAndVersion($languageId, $version) as $term) {
                if ('' !== trim(strip_tags((string) $term->getContent()))) {
                    return true;
                }
            }
        }

        return false;
    }
}
