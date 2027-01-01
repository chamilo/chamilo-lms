<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the human resources managers of a user in Vue. Should be removed before the next major version.
$userId = (int) ($_GET['u'] ?? 0);

header('Location: /admin/'.($userId > 0 ? 'user-hrm/'.$userId : 'user-list'));

exit;
