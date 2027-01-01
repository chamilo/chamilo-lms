<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

/**
 * Deprecated file left here to redirect old links to the catalogue of courses or of sessions, and to the "About" page of
 * the course, where the users subscribe to it.
 *
 * Should be removed before the next major version.
 */
$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

$action = (string) ($_GET['action'] ?? '');
$url = api_get_path(WEB_PATH);

if (in_array($action, ['subscribe_course', 'subscribe_course_validation'], true)) {
    $courseInfo = api_get_course_info((string) ($_GET['course_code'] ?? ''));
    $url .= empty($courseInfo['real_id']) ? 'catalogue/courses' : 'course/'.$courseInfo['real_id'].'/about';
} elseif (in_array($action, ['display_sessions', 'subscribe_to_session', 'search_tag', 'search_session_title'], true)
    || ('' === $action && CoursesAndSessionsCatalog::is(CATALOG_SESSIONS))
) {
    $url .= 'catalogue/sessions';
} else {
    $url .= 'catalogue/courses';
}

header('Location: '.$url);
exit;
