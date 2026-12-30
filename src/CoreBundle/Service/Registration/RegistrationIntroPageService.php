<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Registration;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Page;
use Chamilo\CoreBundle\Entity\PageCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Repository\PageRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The "introduction" custom page shown above the registration form, and the admin shortcut that creates it.
 */
class RegistrationIntroPageService
{
    private const string CATEGORY_TITLE = 'introduction';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PageRepository $pageRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly TranslatorInterface $translator,
        private readonly SettingsManager $settingsManager,
    ) {}

    /**
     * HTML of the enabled introduction page for the current URL, or null when there is none.
     * The content is authored by platform administrators (same trust level as every custom page).
     */
    public function findContent(): ?string
    {
        return $this->findPage()?->getContent();
    }

    /**
     * Returns the editor URL of the introduction page, creating the category and a starter page when none exists.
     * Only meant for platform administrators (the caller checks the role).
     */
    public function createOrGetEditorUrl(User $creator): string
    {
        $page = $this->findPage();

        if (null === $page) {
            $category = $this->em->getRepository(PageCategory::class)->findOneBy(['title' => self::CATEGORY_TITLE]);
            if (null === $category) {
                $category = new PageCategory();
                $category
                    ->setTitle(self::CATEGORY_TITLE)
                    ->setType('cms')
                    ->setCreator($creator)
                ;
                $this->em->persist($category);
                $this->em->flush();
            }

            $page = new Page();
            $page
                ->setTitle($this->translator->trans('Introduction to registration'))
                ->setContent('<p>'.$this->translator->trans('Welcome to the registration process.').'</p>')
                ->setSlug('intro-inscription')
                ->setLocale($this->currentLocale())
                ->setCategory($category)
                ->setEnabled(true)
                ->setCreator($creator)
                ->setUrl($this->accessUrlHelper->getCurrent())
                ->setPosition(1)
            ;
            $this->em->persist($page);
            $this->em->flush();
        }

        return '/resources/pages/edit?id=/api/pages/'.(int) $page->getId().'&admin_origin=platform';
    }

    private function findPage(): ?Page
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();
        if (!$accessUrl instanceof AccessUrl) {
            return null;
        }

        $category = $this->em->getRepository(PageCategory::class)->findOneBy(['title' => self::CATEGORY_TITLE]);
        if (null === $category) {
            return null;
        }

        // Visitor's language, then the platform language (and language-neutral pages). Never a page in another language.
        return $this->pageRepository->findEnabledPageByCategoryWithLocaleFallback(
            $accessUrl,
            self::CATEGORY_TITLE,
            $this->currentLocale(),
            $this->defaultLocale(),
            false
        );
    }

    private function defaultLocale(): string
    {
        $locale = $this->settingsManager->getSetting('platformLanguage', true);

        return \is_string($locale) && '' !== trim($locale) ? $locale : LanguageHelper::getRequestLocale();
    }

    private function currentLocale(): string
    {
        return 'true' === (string) $this->settingsManager->getSetting('language.auto_detect_language_custom_pages', true)
            ? LanguageHelper::getRequestLocale()
            : $this->defaultLocale();
    }
}
