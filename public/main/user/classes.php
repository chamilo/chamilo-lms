<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to my classes in Vue. Should be removed before the next major version.
header('Location: /my-classes?'.http_build_query(array_intersect_key($_GET, ['id' => 0])));

exit;
