<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

if (!api_is_platform_admin(true) && !api_is_teacher()) {
    api_not_allowed(true);
    exit;
}

$params = [];
foreach (['session'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key]) && '' !== $_GET[$key]) {
        $params[$key] = $_GET[$key];
    }
}

$format = $_GET['export'] ?? '';
$path = in_array($format, ['xls', 'csv'], true)
    ? 'reports/teacher-time/session/'.$format
    : 'reporting/teacher-time';

header('Location: '.api_get_path(WEB_PATH).$path.($params ? '?'.http_build_query($params) : ''), true, 303);
exit;
