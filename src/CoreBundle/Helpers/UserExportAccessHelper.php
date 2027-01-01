<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

/**
 * Who may export which user list through main/user/user_export.php. The page is open to session admins, who
 * manage only some sessions: they get the users of those sessions and nothing else.
 */
final class UserExportAccessHelper
{
    /**
     * @param int[]               $sessionIds       every session the request selects (the session parameter and the
     *                                              session of the "course:session" parameter)
     * @param callable(int): bool $canManageSession
     */
    public static function isAllowed(
        bool $isPlatformAdmin,
        array $sessionIds,
        bool $selectsWholeCourse,
        callable $canManageSession
    ): bool {
        if ($isPlatformAdmin) {
            return true;
        }

        // Every user of a course, whatever the session, is not a session admin's data.
        if ($selectsWholeCourse) {
            return false;
        }

        // No session selected would export every user of the platform.
        $requested = array_filter($sessionIds, static fn (int $sessionId): bool => $sessionId > 0);
        if ([] === $requested) {
            return false;
        }

        foreach ($requested as $sessionId) {
            if (!$canManageSession($sessionId)) {
                return false;
            }
        }

        return true;
    }
}
