<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$id = isset($_GET['id_category']) && is_string($_GET['id_category']) && ctype_digit($_GET['id_category']) ? (int) $_GET['id_category'] : 0;
header('Location: /admin/session-category-assign'.($id > 0 ? '?id_category='.$id : ''));
exit;
