<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter;

// The old standalone script must never process a write request. The routed API owns imports and CSRF protection.
if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(false, 'true' === api_get_setting('allow_hr_skills_management'));
SkillModel::isAllowed();
if (!Container::getAuthorizationChecker()->isGranted(SkillAdministrationVoter::WRITE)) {
    api_not_allowed(true);
    exit;
}

header('Location: /admin/skill-import');
exit;
