<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();
if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
$id = filter_var($_GET['skill'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$field = $_GET['action'] ?? '';
$skill = false !== $id ? Container::getSkillRepository()->find($id) : null;
if (!$skill || !in_array($field, ['name', 'code'], true)) {
    http_response_code(404);
    exit;
}
if (!Container::getAuthorizationChecker()->isGranted(SkillAdministrationVoter::TRANSLATE, $skill)) {
    api_not_allowed(true);
    exit;
}
header('Location: /admin/skill-definitions/'.$id.'/translations/'.$field);
exit;
