<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the attempts of a learner in a learning path in Vue. Should be removed before the next major version.
$userId = (int) ($_GET['student_id'] ?? 0);
$lpId = (int) ($_GET['lp_id'] ?? 0);
$courseId = (int) ($_GET['cid'] ?? 0);

if ($userId <= 0 || $lpId <= 0 || $courseId <= 0) {
    header('Location: /reporting/learners'.($userId > 0 ? '/'.$userId : ''));

    exit;
}

header('Location: /reporting/learners/'.$userId.'/learning-paths/'.$lpId.'?'.http_build_query([
    'courseId' => $courseId,
    'sessionId' => (int) ($_GET['id_session'] ?? $_GET['sid'] ?? 0),
]));

exit;
