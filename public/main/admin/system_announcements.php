<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
api_protect_admin_script(true);

if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$url = '/admin/system-announcements';
$action = $_GET['action'] ?? '';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ('add' === $action) {
    $url .= '/create';
} elseif ('edit' === $action && false !== $id) {
    $url .= '/'.$id.'/edit';
}
header('Location: '.$url);
exit;
