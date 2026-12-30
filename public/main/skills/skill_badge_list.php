<?php

/* For licensing terms, see /license.txt */

// Only the routed Symfony endpoints can change badge images.
if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

header('Location: /admin/skill-definitions');
exit;
