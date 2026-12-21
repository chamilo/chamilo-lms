<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();

$query = [];
foreach (['view' => '/\A(?:matrix|permissions|catalog)\z/', 'select_report' => '/\A[a-z0-9_]{1,128}\z/', 'course_context' => '/\A[1-9]\d*:\d+\z/'] as $key => $pattern) {
    if (isset($_GET[$key]) && is_string($_GET[$key]) && preg_match($pattern, $_GET[$key])) {
        $query[$key] = $_GET[$key];
    }
}

header('Location: '.api_get_path(WEB_PATH).'admin/reports-catalog'.($query ? '?'.http_build_query($query) : ''), true, 303);
exit;
