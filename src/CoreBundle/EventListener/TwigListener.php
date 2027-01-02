<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventListener;

use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Serializer\SerializerInterface;
use Twig\Environment;

/**
 * Twig-related event listener. For filters, look into ChamiloExtension.php.
 */
class TwigListener
{
    // Same value LanguageHelper::getWcagIso() falls back to.
    private const string FALLBACK_WCAG_LOCALE = 'en-US';

    public function __construct(
        private readonly Environment $twig,
        private readonly SerializerInterface $serializer,
        private readonly LanguageRepository $languageRepository,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly LanguageHelper $languageHelper,
    ) {}

    public function __invoke(ControllerEvent $event): void
    {
        // Error pages are rendered through a sub-request. Querying the database
        // here would throw again — precisely when the database is what failed —
        // and the error page would never render. Publish neutral values instead:
        // some templates read these globals without a default.
        if (!$event->isMainRequest()) {
            $this->addFallbackGlobals();

            return;
        }

        $currentAccessUrl = $this->accessUrlHelper->getCurrent();
        $user = $this->userHelper->getCurrent();

        $data = null;
        $isAuth = false;
        if ($user) {
            $data = $this->serializer->serialize($user, 'jsonld', [
                'groups' => ['user_json:read'],
            ]);
            $isAuth = true;
        }

        $languages = $this->languageRepository->getAllAvailable()->getQuery()->getArrayResult();

        // Merge in each sub-language's parent isocode (e.g. 'fr_69' => 'fr_FR') so the
        // Vue i18n fallback chain can fall back to the real parent instead of English.
        $parentIsocodes = $this->languageRepository->getParentIsocodesByChildIsocode();
        $rtlIsocodes = LanguageHelper::getRtlIsocodes();
        foreach ($languages as &$language) {
            $language['parentIsocode'] = $parentIsocodes[$language['isocode']] ?? null;
            // Not getTextDirection(): it would query the database for each language, on every request.
            $language['direction'] = \in_array($language['parentIsocode'] ?? $language['isocode'], $rtlIsocodes, true) ? 'rtl' : 'ltr';
        }
        unset($language);

        $textDirection = $this->languageHelper->getTextDirection();

        $this->twig->addGlobal('text_direction', $textDirection);
        $this->twig->addGlobal('is_authenticated', json_encode($isAuth));
        $this->twig->addGlobal('user_json', $data ?? json_encode([]));
        if (!empty($currentAccessUrl)) {
            $this->twig->addGlobal('is_login_url', (int) $currentAccessUrl->isLoginOnly());
            $this->twig->addGlobal('access_url_id', $currentAccessUrl->getId());
        } else {
            // when the URL has not been defined in the access_url table, we need some fallback mechanism
            $this->twig->addGlobal('is_login_url', 0);
            $this->twig->addGlobal('access_url_id', 1);
        }
        $this->twig->addGlobal('languages_json', json_encode($languages));
        $this->twig->addGlobal('wcag_locale', $this->languageHelper->getWcagIso());
    }

    private function addFallbackGlobals(): void
    {
        $this->twig->addGlobal('text_direction', 'ltr');
        $this->twig->addGlobal('is_authenticated', json_encode(false));
        $this->twig->addGlobal('user_json', json_encode([]));
        $this->twig->addGlobal('is_login_url', 0);
        $this->twig->addGlobal('access_url_id', 1);
        $this->twig->addGlobal('languages_json', json_encode([]));
        $this->twig->addGlobal('wcag_locale', self::FALLBACK_WCAG_LOCALE);
    }
}
