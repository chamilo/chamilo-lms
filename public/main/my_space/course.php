<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the courses that the user follows in Vue. Should be removed before the next major version.
$query = http_build_query(array_filter([
    'keyword' => is_string($_GET['keyword'] ?? null) ? $_GET['keyword'] : '',
    'sessionId' => (int) ($_GET['sid'] ?? 0),
    'userId' => (int) ($_GET['user_id'] ?? 0),
]));

header('Location: /reporting/courses'.('' === $query ? '' : '?'.$query));

exit;
