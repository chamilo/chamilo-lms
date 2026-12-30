<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();

$params = [];
foreach (['course', 'teacher', 'session', 'from', 'until'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key]) && '' !== $_GET[$key]) {
        $params[$key] = $_GET[$key];
    }
}

$format = $_GET['export'] ?? '';
$path = in_array($format, ['xls', 'pdf'], true)
    ? 'reports/teacher-time/general/'.$format
    : 'admin/teacher-time';

header('Location: '.api_get_path(WEB_PATH).$path.($params ? '?'.http_build_query($params) : ''), true, 303);
exit;
