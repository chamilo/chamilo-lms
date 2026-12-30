<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the issued badges in Vue. Should be removed before the next major version.
$skillId = (int) ($_GET['skill'] ?? 0);
$userId = (int) ($_GET['user'] ?? 0);
$issueId = (int) ($_GET['download_issue'] ?? 0);
$origin = $_GET['origin'] ?? '';

if ($issueId > 0) {
    $url = '/main/skills/issued.php?'.http_build_query(['issue' => $issueId, 'export' => 1, 'version' => '1' === ($_GET['version'] ?? '') ? 1 : 2]);
} elseif ($skillId > 0 && $userId > 0) {
    $url = '/badge/'.$skillId.'/user/'.$userId.(is_string($origin) && '' !== $origin ? '?'.http_build_query(['origin' => $origin]) : '');
} else {
    $url = '/';
}

header('Location: '.$url);

exit;
