<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

// Deprecated file left here to redirect old links to the submission form of an assignment in Vue. Should be removed before the next major version.
require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

$workId = (int) ($_GET['id'] ?? 0);
if ($workId <= 0) {
    api_not_allowed(true);
}
protectWork(api_get_course_info(), $workId);

$assignment = Container::getAssignmentRepository()->find($workId);
// The address tells the form whether the assignment accepts texts, files or both.
$url = null === $assignment ? null : getWorkSubmitUrl($assignment, (int) api_get_course_int_id(), (int) api_get_session_id(), (int) api_get_group_id());
if (null === $url) {
    api_not_allowed(true);
}

header('Location: '.$url);

exit;
