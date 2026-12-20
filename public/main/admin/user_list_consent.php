<?php

/* For licensing terms, see /license.txt */

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
api_protect_admin_script();

$filters = [];
foreach (['keyword', 'keyword_firstname', 'keyword_lastname', 'keyword_username', 'keyword_email', 'keyword_officialcode', 'keyword_status', 'keyword_active', 'keyword_inactive', 'users_column', 'users_direction'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key])) {
        $filters[$key] = mb_substr($_GET[$key], 0, 255);
    }
}
// Never forward legacy write actions or session tokens.
header('Cache-Control: private, no-store');
header('Location: '.api_get_path(WEB_PATH).'admin/gdpr/requests'.($filters ? '?'.http_build_query($filters) : ''), true, 302);
exit;
