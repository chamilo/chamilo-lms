<?php
/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();

if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$action = $_GET['action'] ?? '';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$url = '/admin/mail-templates';
if ('add' === $action) {
    $url .= '/create';
} elseif ('edit' === $action && $id) {
    $url .= '/'.$id.'/edit';
}
header('Location: '.$url);
exit;
