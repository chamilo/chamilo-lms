<?php

/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_PLATFORM_ADMIN;

api_protect_admin_script();

// Existing bookmarks continue to reach the migrated read-only page.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (false === $id) {
    api_not_allowed(true);
    exit;
}

header('Location: /admin/course-information/'.$id);
exit;
