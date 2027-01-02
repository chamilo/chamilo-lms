<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the business card of a user. Should be removed before the next major version.
$userId = (int) ($_GET['userId'] ?? 0);

header('Location: '.($userId > 0 ? '/social-network/vcard/'.$userId : '/'));

exit;
