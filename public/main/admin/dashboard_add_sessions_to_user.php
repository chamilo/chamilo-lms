<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);
$userId = (int) ($_GET['user'] ?? 0);
if ($userId <= 0 || (!api_is_platform_admin() && !api_is_session_admin())) {
    api_not_allowed(true);
    exit;
}

header('Location: /admin/session-hrm/'.$userId, true, 303);
exit;
