<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();
if ('true' !== api_get_setting('gradebook_enable_grade_model')) {
    api_not_allowed(true);
}

header('Location: /admin/grade-models');
exit;
