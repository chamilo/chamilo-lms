<?php

/* For licensing terms, see /license.txt */

// Only the routed Symfony endpoints can change badge images.
if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
header('Location: '.(false !== $id ? '/admin/skill-badges/'.$id.'/edit' : '/admin/skill-definitions'));
exit;
