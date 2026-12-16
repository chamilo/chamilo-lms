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
        $actor = api_get_current_user();
        $urls = Container::getAccessUrlRepository();
        $accessUrls = Container::getAccessUrlUtil();
        $url = $accessUrls->getCurrent();

        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$urls->isUrlActiveForUser($url, $actor)
            || ($accessUrls->isMultiple() && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()
            || !api_is_platform_admin() || api_is_student_view_active()
            || api_get_course_int_id() > 0 || api_get_session_id() > 0 || api_get_group_id() > 0
        ) {
            throw new AccessDeniedHttpException();
        }

        return $url;
    }

    public static function canManageLifecycle(): bool
    {
        $actor = api_get_current_user();

        return $actor instanceof User && api_is_platform_admin()
            && (!Container::getAccessUrlUtil()->isMultiple()
                || ($actor->isSuperAdmin() && Container::getAccessUrlScopeHelper()->isUnrestricted($actor)));
    }
}
