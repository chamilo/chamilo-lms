<?php

/* For licensing terms, see /license.txt */

require_once __DIR__.'/../inc/global.inc.php';

// The group tool is served by the Vue views. This stub only keeps old links working.
api_protect_course_script(true);

$groupId = api_get_group_id();
GroupManager::redirectToVueView($groupId > 0 ? 'groups/'.$groupId.'/members' : 'groups', $groupId);
