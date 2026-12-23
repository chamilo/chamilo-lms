<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the course home in Vue. Should be removed before the next major version.
$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

$courseCode = $_GET['cDir'] ?? $_GET['cidReq'] ?? '';
$courseId = is_string($courseCode) && '' !== $courseCode ? (int) api_get_course_int_id($courseCode) : (int) ($_GET['cid'] ?? 0);
$sessionId = (int) ($_GET['id_session'] ?? $_GET['sid'] ?? 0);

header('Location: '.($courseId > 0 ? '/course/'.$courseId.'/home?sid='.$sessionId : '/courses'));

exit;
