<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the report of a learner in Vue. Should be removed before the next major version.
$studentId = (int) ($_GET['student'] ?? 0);
$courseId = (int) ($_GET['cid'] ?? 0);
$sessionId = (int) ($_GET['sid'] ?? 0) ?: (int) ($_GET['id_session'] ?? 0);

$url = '/reporting/learners';
if ($studentId > 0) {
    $url .= '/'.$studentId;
    if ('all_attendance' === ($_GET['action'] ?? '')) {
        $url .= '/attendances';
    } elseif ($courseId > 0) {
        $url .= '/courses/'.$courseId.($sessionId > 0 ? '?sid='.$sessionId : '');
    }
}

header('Location: '.$url);

exit;
