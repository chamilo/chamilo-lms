<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

if (!api_is_allowed_to_create_course() && !api_is_hrm()) {
    api_not_allowed(true);

    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD', true, 405);

    exit;
}

$params = [];
foreach ($_GET as $key => $value) {
    if (!is_string($key) || (!in_array($key, ['session_id', 'date_begin', 'date_end'], true) && !str_starts_with($key, 'extra_'))) {
        continue;
    }
    if (is_array($value) && str_starts_with($key, 'extra_')) {
        $value = $value[$key] ?? null;
    }
    if (!is_string($value)) {
        http_response_code(400);

        exit;
    }
    if ('' !== $value) {
        $params[$key] = $value;
    }
}

$target = isset($_GET['export']) && !empty($params['session_id'])
    ? '/api/global-reporting/session-certificates.csv'
    : '/reporting/session-certificates';

header('Location: '.$target.([] === $params ? '' : '?'.http_build_query($params)), true, 303);

exit;
