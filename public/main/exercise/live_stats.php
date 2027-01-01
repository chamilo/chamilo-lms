<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the live results of a test in Vue. Should be removed before the next
// major version.
require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

$exerciseId = (int) ($_GET['exerciseId'] ?? 0);
if (!ExerciseLib::exerciseBelongsToCourse($exerciseId, api_get_course_int_id(), api_get_session_id())) {
    api_not_allowed(true);
}

header('Location: '.ExerciseLib::buildVueToolUrl($exerciseId.'/live-results'));

exit;
