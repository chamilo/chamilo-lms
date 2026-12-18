<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();
api_protect_limit_for_session_admin();
if (api_is_student_view_active()) {
    api_not_allowed(true);
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

// Only forward selection IDs; old compare/move flags must never trigger an action.
$params = [];
foreach (['course_id', 'source_session_id', 'destination_session_id'] as $key) {
    $value = $_GET[$key] ?? null;
    if (is_string($value) && ctype_digit($value)) {
        $params[$key] = (int) $value;
    }
}
header('Location: /admin/session-results-move'.($params ? '?'.http_build_query($params) : ''));
exit;
