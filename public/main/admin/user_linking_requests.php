<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();
if ('true' !== api_get_setting('admin.show_link_request_hrm_user')) {
    api_not_allowed(true);
}

// Old action links must never change a relation through GET.
$hrmId = filter_var($_GET['hrm'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
header('Location: /admin/student-linking-requests'.($hrmId ? '?hrm='.$hrmId : ''));
exit;
