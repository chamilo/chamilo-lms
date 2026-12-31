<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the social groups in Vue. Should be removed before the next major version.
$tabs = ['mygroups' => 'mine', 'pop' => 'popular'];
$tab = $tabs[$_GET['view'] ?? ''] ?? null;

header('Location: /resources/usergroups'.(null === $tab ? '' : '?tab='.$tab));

exit;
