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

$ou = $_GET['annee'] ?? null;
$query = is_string($ou) && preg_match('/^[^\x00-\x1F\x7F]{1,100}$/uD', $ou) ? ['ou' => $ou] : [];
header('Location: /admin/ldap-course-import'.($query ? '?'.http_build_query($query) : ''));
exit;
