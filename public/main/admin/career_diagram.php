<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the career diagram in Vue. Should be removed before the next major version.
$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

if ('false' === api_get_setting('session.allow_career_diagram')) {
    api_not_allowed(true);
}

$careerId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if (empty($careerId)) {
    api_not_allowed(true);
}

// Redirect to user/career_diagram.php if not admin/drh BT#18720
if (!(api_is_platform_admin() || api_is_hrm())) {
    $url = api_get_path(WEB_CODE_PATH).'user/career_diagram.php?career_id='.$careerId;
    api_location($url);
}

$allowCareer = ('true' === api_get_setting('session.allow_session_admin_read_careers'));
api_protect_admin_script($allowCareer);

header('Location: /admin/careers/'.$careerId.'/diagram');

exit;
