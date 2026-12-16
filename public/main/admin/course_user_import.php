<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_PLATFORM_ADMIN;
api_protect_admin_script();

// Preserve legacy bookmarks without replaying old CSV submissions.
header('Location: '.api_get_path(WEB_PATH).'admin/course-user-import', true, 303);
exit;
