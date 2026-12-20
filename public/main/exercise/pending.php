<?php

/* For licensing terms, see /license.txt */

/**
 * Deprecated: the pending exercise attempts page is now the Vue page /courses/exercise/pending-attempts,
 * which reads the same filters from the query string. Kept as a redirect for old links and bookmarks;
 * should be removed before the next major version.
 */
require_once __DIR__.'/../inc/global.inc.php';

$query = http_build_query($_GET);

header('Location: '.api_get_path(WEB_PATH).'courses/exercise/pending-attempts'.('' === $query ? '' : '?'.$query));
exit;
