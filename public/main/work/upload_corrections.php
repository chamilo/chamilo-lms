<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to an assignment, where the corrections are uploaded, in Vue. Should be removed before the next major version.
require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

$workId = (int) ($_REQUEST['id'] ?? 0);
redirectToWorkInVue($workId > 0 ? 'submission/'.$workId : '');
