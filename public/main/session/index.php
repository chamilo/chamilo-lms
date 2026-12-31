<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the page of a session in Vue. Should be removed before the next
// major version.
$sessionId = (int) ($_GET['session_id'] ?? 0);
$courseId = (int) ($_GET['course_id'] ?? 0);

header('Location: /sessions'.($sessionId > 0 ? '/'.$sessionId.($courseId > 0 ? '?course_id='.$courseId : '') : ''));

exit;
