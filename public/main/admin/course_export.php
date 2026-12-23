<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_PLATFORM_ADMIN;
api_protect_admin_script();

// Keep legacy bookmarks working without replaying an old POST.
header('Location: '.api_get_path(WEB_PATH).'admin/course-export', true, 303);
exit;
