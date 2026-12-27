<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Shared access checks for the Symfony administration and legacy lifecycle hooks. */
final class PluginAdministrationAccess
{
    public static function requireCurrentPortal(Request $request): AccessUrl
    {
        $actor = Container::$container->get(UserHelper::class)->getCurrent();
        $urls = Container::getAccessUrlRepository();
        $accessUrls = Container::getAccessUrlUtil();
        $url = $accessUrls->getCurrent();

        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$urls->isUrlActiveForUser($url, $actor)
            || ($accessUrls->isMultiple() && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$accessUrls->isLegacyContextOf($actor, $url)
            || !Container::$container->get(UserHelper::class)->isPlatformAdmin() || Container::$container->get(StudentViewHelper::class)->isActive()
            || Container::$container->get(CidReqHelper::class)->hasContext()
        ) {
            throw new AccessDeniedHttpException();
        }

        return $url;
    }

    public static function canManageLifecycle(): bool
    {
        $actor = Container::$container->get(UserHelper::class)->getCurrent();

        return $actor instanceof User && Container::$container->get(UserHelper::class)->isPlatformAdmin()
            && (!Container::getAccessUrlUtil()->isMultiple()
                || ($actor->isSuperAdmin() && Container::getAccessUrlScopeHelper()->isUnrestricted($actor)));
    }
}
