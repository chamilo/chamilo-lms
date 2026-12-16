<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);

if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET') || isset($_GET['ajax'])) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$params = [];
foreach (['session_id', 'selected_course', 'exerciseId'] as $key) {
    if (isset($_GET[$key]) && is_scalar($_GET[$key]) && ctype_digit((string) $_GET[$key])) {
        $params[$key] = (int) $_GET[$key];
    }
}
header('Location: /admin/exercise-results-export'.([] === $params ? '' : '?'.http_build_query($params)));
exit;
