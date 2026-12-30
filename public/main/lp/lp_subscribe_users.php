<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

// Deprecated file left here to redirect old links to the learning path subscriptions in Vue. Should be removed before the next major version.
require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script();

$subscriptionSettings = learnpath::getSubscriptionSettings();
if (false == $subscriptionSettings['allow_add_users_to_lp']) {
    api_not_allowed(true);
}
$is_allowed_to_edit = api_is_allowed_to_edit(false, true, false, false);

if (!$is_allowed_to_edit) {
    api_not_allowed(true);
}

$lpId = isset($_GET['lp_id']) ? (int) $_GET['lp_id'] : 0;

if (!learnpath::lpBelongsToCurrentCourse($lpId)) {
    api_not_allowed(true);
}

$resourceNodeId = (int) (Container::getLpRepository()->find($lpId)?->getResourceNode()?->getId() ?? 0);
if ($resourceNodeId <= 0) {
    api_not_allowed(true);
}

header('Location: '.api_get_path(WEB_PATH).'resources/lp/'.$resourceNodeId.'/advanced-access?'.http_build_query([
    'lp_id' => $lpId,
    'cid' => api_get_course_int_id(),
    'sid' => api_get_session_id(),
    'gid' => api_get_group_id(),
    'isStudentView' => 'false',
]));

exit;
