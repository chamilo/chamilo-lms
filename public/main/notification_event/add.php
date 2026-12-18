<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\NotificationEventAdministrationAccess;

require_once __DIR__.'/../../main/inc/global.inc.php';

api_protect_admin_script();
if (!NotificationEventAdministrationAccess::canManage()) {
    api_not_allowed(true);
    exit;
}

if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '') && 'HEAD' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

header('Location: /admin/notification-events/create');
exit;
