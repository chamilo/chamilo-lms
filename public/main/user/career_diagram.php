<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

/*
 * Requires extra_field_values.field_value to be longtext to save diagram data.
 */

use Chamilo\CoreBundle\Framework\Container;

require_once __DIR__.'/../inc/global.inc.php';

if ('true' !== api_get_setting('session.allow_career_diagram')) {
    api_not_allowed(true);
}
api_block_anonymous_users();

$this_section = SECTION_COURSES;

$actor = api_get_current_user();
$careerIdentifier = $_GET['career_id'] ?? '';
$userId = filter_var($_GET['user_id'] ?? $actor?->getId(), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if (!$actor || !$actor->isActive() || !is_string($careerIdentifier) || '' === trim($careerIdentifier) || false === $userId) {
    api_not_allowed(true);
}
$careerIdentifier = trim($careerIdentifier);
$actorId = (int) $actor->getId();
$isAdmin = api_is_platform_admin();

// A career membership is not permission to read another learner's results.
if ($userId !== $actorId && !$isAdmin && !api_is_hrm()) {
    api_not_allowed(true);
}

$target = $userId === $actorId ? $actor : api_get_user_entity($userId);
$accessUrls = Container::getAccessUrlUtil();
$portal = $accessUrls->getCurrent();
$request = Container::getRequest();
$urls = Container::getAccessUrlRepository();
if (!$target || !$portal || !$urls->isUrlActiveForUser($portal, $actor)
    || ($accessUrls->isMultiple() && (!$request || $portal->getUrl() !== $request->getSchemeAndHttpHost().'/'))
) {
    api_not_allowed(true);
}

// Use the existing reporting portal scope, including managed descendants for global admins.
$targetInScope = $urls->isUrlActiveForUser($portal, $target);
if (!$targetInScope && $isAdmin) {
    $reportUrlIds = Container::getAccessUrlScopeHelper()->getReportUrlIds($actor, (int) $portal->getId());
    foreach (array_intersect($reportUrlIds, api_get_access_url_from_user($userId)) as $urlId) {
        $targetPortal = api_get_url_entity((int) $urlId);
        if ($targetPortal && $urls->isUrlActiveForUser($targetPortal, $target)) {
            $targetInScope = true;

            break;
        }
    }
}
if (!$targetInScope) {
    api_not_allowed(true);
}

if ($userId !== $actorId && !$isAdmin) {
    // Preserve the existing reporting workflow exception for students, not teachers or administrators.
    $allStudents = in_array(strtolower(trim((string) api_get_setting('workflows.hrm_allow_access_to_all_students'))), ['true', '1'], true);
    if (!UserManager::is_user_followed_by_hrm($userId, $actorId) && !($allStudents && STUDENT === $target->getStatus())) {
        api_not_allowed(true);
    }
}

$career = new Career();
$careerInfo = $career->getCareerFromId($careerIdentifier);

if (empty($careerInfo)) {
    api_not_allowed(true);
}

$careerId = (int) $careerInfo['id'];

// Administrators may inspect the career structure even without a personal enrollment.
if (!$isAdmin && !UserManager::userHasCareer($userId, $careerId)) {
    api_not_allowed(true);
}

// Keep old links (including external identifiers and iframe consumers) working.
$compact = isset($_REQUEST['iframe']) && 1 === (int) $_REQUEST['iframe'];
$path = $compact ? 'reporting/career-diagram/compact' : 'reporting/career-diagram';
api_location(api_get_path(WEB_PATH).$path.'?'.http_build_query([
    'career_id' => $careerIdentifier,
    'user_id' => $userId,
]));
