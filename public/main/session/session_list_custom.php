<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the session list in Vue. Should be removed before the next major version.
$query = array_intersect_key($_GET, ['keyword' => 1, 'id_category' => 1, 'list_type' => 1, 'course_id' => 1]);
header('Location: /admin/session-list'.([] === $query ? '' : '?'.http_build_query($query)));

exit;
