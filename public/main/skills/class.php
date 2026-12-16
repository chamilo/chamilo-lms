<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Component\Badge\OpenBadge1;
use Chamilo\CoreBundle\Component\Badge\OpenBadge2;
use Chamilo\CoreBundle\Entity\Skill;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/../inc/global.inc.php';

$version = $_GET['version'] ?? '2';
if (!in_array($version, ['1', '2'], true)) {
    (new JsonResponse(['error' => 'Unsupported badge version.'], 400))->send();

    exit;
}

$id = filter_var($_GET['id'] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$skill = false !== $id ? Database::getManager()->find(Skill::class, $id) : null;
if (!$skill instanceof Skill || $skill->getAccessUrlId() !== api_get_current_access_url_id()) {
    (new JsonResponse(['error' => 'Badge not found.'], 404))->send();

    exit;
}

try {
    if ('1' === $version && '1' === ($_GET['criteria'] ?? null)) {
        // Criteria are intentionally public, but never render author-supplied HTML.
        $badge = OpenBadge2::badge($skill);
        $title = htmlspecialchars($badge['name'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $criteria = htmlspecialchars($badge['criteria']['narrative'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $response = new Response('<!doctype html><html><head><meta charset="utf-8"><title>'.$title.'</title></head><body><h1>'.$title.'</h1><p>'.$criteria.'</p></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Security-Policy' => "default-src 'none'"]);
    } else {
        $response = new JsonResponse('1' === $version ? OpenBadge1::badge($skill) : OpenBadge2::badge($skill));
    }
    $response->headers->set('Cache-Control', 'no-store');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    $response->send();
} catch (Throwable $exception) {
    error_log('[OpenBadges] Badge class unavailable: '.$exception->getMessage());
    (new JsonResponse(['error' => 'The badge metadata is incomplete or unavailable.'], 503))->send();
}

exit;
