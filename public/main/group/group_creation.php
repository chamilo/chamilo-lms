<?php

/* For licensing terms, see /license.txt */

require_once __DIR__.'/../inc/global.inc.php';

// The group tool is served by the Vue views. This stub only keeps old links working.
api_protect_course_script(true);

$categoryId = (int) ($_GET['category_id'] ?? 0);
GroupManager::redirectToVueView('groups/new', 0, $categoryId > 0 ? ['categoryId' => $categoryId] : []);
