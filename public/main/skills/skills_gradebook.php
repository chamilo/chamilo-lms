<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter;

// The routed API is the only administrative write path for this page.
if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(false, 'true' === api_get_setting('allow_hr_skills_management'));
SkillModel::isAllowed();
if (!Container::getAuthorizationChecker()->isGranted(SkillAdministrationVoter::VIEW)) {
    api_not_allowed(true);
    exit;
}

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ('add_skill' === ($_GET['action'] ?? '') && false !== $id) {
    header('Location: /admin/skill-gradebooks/'.$id.'/edit');
} else {
    header('Location: /admin/skill-gradebooks');
}
exit;
