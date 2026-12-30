<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

$allowCareer = ('true' === api_get_setting('session.allow_session_admin_read_careers'));
api_protect_admin_script($allowCareer);

$filter = filter_var($_GET['filter'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
header('Location: /admin/career-dashboard'.($filter ? '?filter='.$filter : ''));
exit;
