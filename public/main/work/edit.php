<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to a submission, which is edited from the list, in Vue. Should be removed before the next major version.
require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

$workId = (int) ($_REQUEST['id'] ?? 0);
redirectToWorkInVue($workId > 0 ? 'submission/'.$workId : '');
