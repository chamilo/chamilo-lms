<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Notification event definitions are shared by every access URL. */
final class NotificationEventAdministrationAccess
{
    public static function canManage(): bool
    {
        $actor = api_get_current_user();
        if (!$actor instanceof User || !$actor->isActive() || !api_is_platform_admin() || api_is_student_view_active()
            || (api_is_session_admin() && 'true' === Container::getSettingsManager()->getSetting('limit_session_admin_role', true))) {
            return false;
        }

        return Container::getAccessUrlRepository()->count([]) <= 1
            || ($actor->isSuperAdmin() && Container::getAccessUrlScopeHelper()->isUnrestricted($actor));
    }

    public static function requireAccess(Request $request): void
    {
        $actor = api_get_current_user();
        $urls = Container::getAccessUrlRepository();
        // Do not use the legacy fallback to the first portal for an unknown host.
        $url = $urls->count([]) > 1
            ? $urls->findOneBy(['url' => $request->getSchemeAndHttpHost().'/'])
            : Container::getAccessUrlUtil()->getFirstAccessUrl();
        if (!self::canManage() || !$actor instanceof User || !$url instanceof AccessUrl
            || 1 !== $url->getActive() || $url->isLoginOnly() || !$urls->isUrlActiveForUser($url, $actor)
            || api_get_course_int_id() > 0 || api_get_session_id() > 0 || api_get_group_id() > 0) {
            throw new AccessDeniedHttpException();
        }
    }
}
