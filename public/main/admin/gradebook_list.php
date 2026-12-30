<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();
if (!in_array(api_get_setting('gradebook.gradebook_dependency'), ['true', true], true)) {
    api_not_allowed(true);
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$action = $_GET['action'] ?? 'list';
$path = '/admin/gradebooks';
$query = [];
if ('add' === $action) {
    $path .= '/add';
} elseif ('edit' === $action) {
    if (!$id) {
        http_response_code(400);
        exit;
    }
    $path .= '/'.$id.'/edit';
}
if (isset($_GET['keyword']) && is_string($_GET['keyword'])) {
    $query['keyword'] = $_GET['keyword'];
}
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
if ($page > 1) {
    $query['/admin/gradebooks' === $path ? 'page' : 'listPage'] = $page;
}

header('Location: '.$path.($query ? '?'.http_build_query($query) : ''));
exit;
