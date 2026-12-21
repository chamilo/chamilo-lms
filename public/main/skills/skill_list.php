<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(false, 'true' === api_get_setting('allow_hr_skills_management'));
SkillModel::isAllowed();
if (!Container::getAuthorizationChecker()->isGranted(SkillAdministrationVoter::VIEW)) {
    api_not_allowed(true);
    exit;
}

if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

// Legacy enable/disable URLs never change state. Use the protected Vue actions instead.
$tag = filter_var($_GET['tag_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$url = '/admin/skill-definitions';
if (false !== $tag) {
    $url .= '?'.http_build_query(['tag_id' => $tag]);
}
header('Location: '.$url);
exit;
