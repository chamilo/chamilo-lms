<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\SkillRelUser;

/**
 * Download an issued badge as an image. Its information is the Vue page /badge/{id}: the other links are redirected.
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 * @author José Loguercio Silva <jose.loguercio@beeznest.com>
 * @author Julio Montoya
 */
require_once __DIR__.'/../inc/global.inc.php';

$issue = isset($_REQUEST['issue']) ? (int) $_REQUEST['issue'] : 0;
$version = $_GET['version'] ?? '2';
if ($issue <= 0 || !in_array($version, ['1', '2'], true)) {
    api_not_allowed(true);

    exit;
}

$issueUrl = api_get_path(WEB_PATH).'badge/'.$issue;

if (isset($_REQUEST['export'])) {
    $skillRelUser = Database::getManager()->find(SkillRelUser::class, $issue);
    if (!SkillModel::isToolAvailable() || null === $skillRelUser?->getSkill()) {
        api_not_allowed(true);

        exit;
    }

    // It checks who asks for it.
    SkillModel::exportBadge($skillRelUser->getSkill(), $skillRelUser, $issueUrl, (int) $version);
}

header('Location: '.$issueUrl);

exit;
