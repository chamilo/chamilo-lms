<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);
$sessionId = (int) ($_GET['session_id'] ?? 0);
if (!SessionManager::canManageSessionId($sessionId) || 'true' !== api_get_setting('announcement.allow_scheduled_announcements')) {
    api_not_allowed(true);
}
if ('GET' !== $_SERVER['REQUEST_METHOD']) {
    http_response_code(405);
    exit;
}
// Old links are navigation only; all mutations now use origin-protected Symfony endpoints.
header('Location: /admin/session-scheduled-announcements/'.$sessionId);
exit;
