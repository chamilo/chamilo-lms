<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the report on the questions of the learning paths in Vue. Should be removed before the next major version.
$courseId = (int) ($_GET['cid'] ?? 0);

header('Location: '.($courseId > 0
    ? '/resources/course-reporting/learning-paths?'.http_build_query(['mode' => 'questions', 'cid' => $courseId, 'sid' => (int) ($_GET['sid'] ?? $_REQUEST['session_id'] ?? 0), 'gid' => 0])
    : '/admin/reports-catalog'));

exit;
