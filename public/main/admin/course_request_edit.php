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
$id = is_scalar($_GET['id'] ?? null) ? max(0, (int) $_GET['id']) : 0;
header('Location: '.api_get_path(WEB_PATH).($id ? 'admin/course-requests/edit/'.$id : 'admin/course-requests/pending'), true, 303);
exit;
