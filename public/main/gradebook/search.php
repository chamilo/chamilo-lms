<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the certificates search in Vue. Should be removed before the next major version.
header('Location: /certificates/search?'.http_build_query([
    'userId' => $_GET['id'] ?? null,
    'firstname' => $_GET['firstname'] ?? null,
    'lastname' => $_GET['lastname'] ?? null,
]));

exit;
