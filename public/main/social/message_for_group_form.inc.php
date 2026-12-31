<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to a social group in Vue. Should be removed before the next major version.
$groupId = (int) ($_GET['group_id'] ?? 0);

header('Location: /resources/usergroups'.($groupId > 0 ? '/show/'.$groupId : ''));

exit;
