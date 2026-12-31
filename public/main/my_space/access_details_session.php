<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the activity report of a learner in Vue. Should be removed before the next major version.
$userId = (int) ($_GET['user_id'] ?? 0);

if ($userId <= 0) {
    header('Location: /reporting/learners');

    exit;
}

$query = http_build_query(array_filter([
    'cid' => (int) ($_GET['cid'] ?? 0),
    'sid' => (int) ($_GET['sid'] ?? 0),
]));

header('Location: /reporting/learners/'.$userId.'/activity-report'.('' === $query ? '' : '?'.$query));

exit;
