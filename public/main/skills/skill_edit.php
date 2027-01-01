<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the form of a skill in Vue. Should be removed before the next
// major version.
$query = [];
foreach (['return_skill'] as $name) {
    $value = (int) ($_GET[$name] ?? 0);
    if ($value > 0) {
        $query[$name] = $value;
    }
}
if ('skill-wheel' === ($_GET['origin'] ?? '')) {
    $query['origin'] = 'skill-wheel';
}
$skillId = (int) ($_GET['id'] ?? 0);
header('Location: /admin/skill-definitions'.($skillId > 0 ? '/'.$skillId.'/edit'.([] === $query ? '' : '?'.http_build_query($query)) : ''));

exit;
