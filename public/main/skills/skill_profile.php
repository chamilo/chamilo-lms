<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillLevelAdministrationVoter;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();
if (!Container::getAuthorizationChecker()->isGranted(SkillLevelAdministrationVoter::MANAGE)) {
    api_not_allowed(true);
    exit;
}

if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$action = $_GET['action'] ?? '';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$url = '/admin/skill-levels/profiles';
if ('edit' === $action && false !== $id) {
    $url .= '/'.$id.'/edit';
} elseif ('add' === $action) {
    $url .= '/create';
}

// Old mutation URLs only navigate to the new list. All writes require protected POST requests.
header('Location: '.$url);
exit;
