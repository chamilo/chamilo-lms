<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the sessions of the tutor in Vue. Should be removed before the next major version.
$keyword = is_string($_GET['keyword'] ?? null) ? trim($_GET['keyword']) : '';
header('Location: /course-sessions'.('' === $keyword ? '' : '?'.http_build_query(['name' => $keyword])));

exit;
