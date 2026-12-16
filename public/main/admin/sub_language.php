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

$id = $_GET['sub_language_id'] ?? null;
if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
    $query = [];
    $term = $_GET['txt_search_word'] ?? null;
    if (is_string($term) && mb_strlen($term) <= 500) {
        $query['txt_search_word'] = $term;
    }
    header('Location: /admin/languages/'.(int) $id.'/terms'.($query ? '?'.http_build_query($query) : ''));
    exit;
}
header('Location: /admin/languages');
exit;
