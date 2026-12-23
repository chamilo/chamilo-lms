<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);
if (!api_is_platform_admin()) {
    api_not_allowed(true);

    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD', true, 405);

    exit;
}

$userId = filter_var($_GET['user'] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (false === $userId) {
    api_not_allowed(true);

    exit;
}

header('Location: /admin/hrm-courses/'.$userId, true, 303);

exit;
