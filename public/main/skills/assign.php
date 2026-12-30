<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the assignment of skills in Vue. Should be removed before the next major version.
$userId = (int) ($_GET['user'] ?? 0);
// "current_value" is the skill chosen in the last select, "id" the one of the first.
$skillId = (int) ($_GET['current_value'] ?? 0) ?: (int) ($_GET['id'] ?? 0);

header('Location: '.($userId > 0 ? '/skill/assign/'.$userId.($skillId > 0 ? '?skillId='.$skillId : '') : '/skill/wheel'));

exit;
