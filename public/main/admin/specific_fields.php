<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the specific search fields in Vue. Should be removed before the next major version.
header('Location: /admin/specific-search-fields?'.http_build_query(array_intersect_key($_GET, ['sort' => 0, 'direction' => 0])));

exit;
