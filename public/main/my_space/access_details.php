<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the connections of a learner to a course in Vue. Should be removed before the next major version.
$userId = (int) ($_GET['student'] ?? 0);
$courseId = (int) ($_GET['cid'] ?? 0);

if ($userId <= 0 || $courseId <= 0) {
    header('Location: /reporting/learners'.($userId > 0 ? '/'.$userId : ''));

    exit;
}

header('Location: /reporting/learners/'.$userId.'/courses/'.$courseId.'/access-details?'.http_build_query(array_filter([
    'sid' => (int) ($_GET['id_session'] ?? 0),
    'startDate' => is_string($_GET['from'] ?? null) ? $_GET['from'] : '',
    'endDate' => is_string($_GET['to'] ?? null) ? $_GET['to'] : '',
    'mode' => 'month' === ($_GET['type'] ?? '') ? 'month' : '',
])));

exit;
