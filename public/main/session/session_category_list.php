<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);
api_protect_limit_for_session_admin();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

if (isset($_GET['action'])) {
    // Legacy mutation links must never delete categories on a GET request.
    http_response_code(405);
    exit;
}
$query = [];
foreach (['keyword', 'sort', 'order'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key])) {
        $query[$key] = $_GET[$key];
    }
}
if (isset($_GET['page']) && is_string($_GET['page']) && ctype_digit($_GET['page'])) {
    $query['page'] = min(100000, (int) $_GET['page'] + 1);
}
header('Location: /admin/session-categories'.($query ? '?'.http_build_query($query) : ''));
exit;
