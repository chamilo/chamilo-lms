<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the report on resources of a course in Vue. Should be removed before the next major version.
$courseId = (int) ($_GET['cid'] ?? 0);
$query = http_build_query([
    'cid' => $courseId,
    'sid' => (int) ($_GET['sid'] ?? $_GET['id_session'] ?? 0),
    'gid' => (int) ($_GET['gid'] ?? 0),
]);

header('Location: '.($courseId > 0 ? '/resources/course-reporting/resources?'.$query : '/courses'));

exit;
