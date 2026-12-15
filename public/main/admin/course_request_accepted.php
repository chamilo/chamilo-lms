<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
if (!api_protect_admin_script()) {
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$query = array_intersect_key($_GET, array_flip(['keyword', 'sort', 'direction', 'page']));
$query = array_filter($query, 'is_scalar');
header('Location: '.api_get_path(WEB_PATH).'admin/course-requests/accepted'.($query ? '?'.http_build_query($query) : ''), true, 303);
exit;
