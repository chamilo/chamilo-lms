<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

if ('true' !== api_get_setting('admin.show_link_request_hrm_user') || !api_is_hrm()) {
    api_not_allowed(true);
}

// The old URL remains a navigation entry point only.
header('Location: /social/request-linking', true, 303);
exit;
