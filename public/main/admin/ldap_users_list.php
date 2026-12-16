<?php
/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
api_protect_admin_script();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

// Historic session bookmarks must not trigger a platform import.
$sessionId = $_GET['id_session'] ?? null;
if (is_string($sessionId) && ctype_digit($sessionId) && (int) $sessionId > 0) {
    header('Location: /admin/session-ldap-import');
    exit;
}

// Preserve search filters, not the obsolete GET mutation actions or security tokens.
$query = [];
foreach (['username', 'firstname', 'lastname', 'type'] as $field) {
    $value = $_GET['keyword_'.$field] ?? null;
    if (is_string($value) && preg_match('/^[^\x00-\x1F\x7F]{1,100}$/uD', $value)) {
        $query[$field] = $value;
    }
}
header('Location: /admin/ldap-users-import'.($query ? '?'.http_build_query($query) : ''));
exit;
