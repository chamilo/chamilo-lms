<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the session reports in Vue and to their PDF exports. Should be removed before the next major version.
$sessionId = (int) ($_GET['session_to_export'] ?? 0);

if ('export_to_pdf' !== ($_GET['action'] ?? '') || $sessionId <= 0) {
    header('Location: /reporting/sessions');

    exit;
}

$allLearners = 1 === (int) ($_GET['all_students'] ?? 0);

header('Location: /api/global-reporting/sessions/'.$sessionId.($allLearners ? '/learner-reports.zip?' : '/learner-report.pdf?').http_build_query(array_filter([
    'type' => 'achievement' === ($_GET['type'] ?? '') ? 'achievement' : 'attendance',
    'userId' => $allLearners ? 0 : (int) ($_GET['student'] ?? 0),
    'hideConnectionTime' => (int) ($_GET['hide_connection_time'] ?? 0),
])));

exit;
