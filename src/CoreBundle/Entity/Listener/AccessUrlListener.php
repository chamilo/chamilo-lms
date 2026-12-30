<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity\Listener;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelColorTheme;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\ORM\Event\PrePersistEventArgs;

readonly class AccessUrlListener
{
    public function __construct(
        private AccessUrlHelper $accessUrlHelper,
        private AccessUrlRepository $accessUrlRepo,
    ) {}

    public function prePersist(AccessUrl $accessUrl, PrePersistEventArgs $args): void
    {
        $firstAccessUrl = $this->accessUrlHelper->getFirstAccessUrl();

        if (!$firstAccessUrl) {
            $accessUrl->setIsLoginOnly(false);

            return;
        }

        // Only one URL may be the login-only one: once it exists, a new URL can never be another.
        // It is no longer forced as the parent of the new URL: the login page redirects to any
        // URL whatever its place in the hierarchy.
        if (null !== $this->accessUrlRepo->getOnlyLoginAccessUrl()) {
            $accessUrl->setIsLoginOnly(false);
        }

        if ($accessUrl->isLoginOnly()) {
            $accessUrl->setActive(1);
        }

        // A caller (e.g. the URL management page's parent selector) may already have chosen
        // an explicit parent before persisting; only fall back to the first URL when none was set.
        if (null !== $accessUrl->getSuperior()) {
            $this->inheritColorTheme($accessUrl, $accessUrl->getSuperior());

            return;
        }

        $accessUrl
            ->setSuperior($firstAccessUrl)
            ->setParentResourceNode($firstAccessUrl->resourceNode->getId())
        ;

        $this->inheritColorTheme($accessUrl, $firstAccessUrl);
    }

    /**
     * Copies the parent's active color theme so a new URL is not left themeless.
     * The relation cascades on persist, so no explicit persist/flush is needed here.
     */
    private function inheritColorTheme(AccessUrl $accessUrl, AccessUrl $parentAccessUrl): void
    {
        if (null !== $accessUrl->getActiveColorTheme()) {
            return;
        }

        $parentColorTheme = $parentAccessUrl->getActiveColorTheme()?->getColorTheme();

        if (null === $parentColorTheme) {
            return;
        }

        $accessUrl->addColorTheme(
            (new AccessUrlRelColorTheme())
                ->setColorTheme($parentColorTheme)
                ->setActive(true)
        );
    }
}
