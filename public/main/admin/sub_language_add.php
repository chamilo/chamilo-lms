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

$id = $_GET['id'] ?? null;
if ('definenewsublanguage' === ($_GET['action'] ?? null) && is_string($id) && ctype_digit($id) && (int) $id > 0) {
    header('Location: /admin/languages/'.(int) $id.'/create-sub-language');
    exit;
}

// Deletion requires a new confirmation in the Vue list.
header('Location: /admin/languages');
exit;
