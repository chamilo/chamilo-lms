<?php

/* For licensing terms, see /license.txt */

/**
 * Deprecated: the pending assignments page is now the Vue page /courses/assignments/pending.
 * Kept as a redirect for old links and bookmarks; should be removed before the next major version.
 */
require_once __DIR__.'/../inc/global.inc.php';

$params = [];
foreach (['course', 'status'] as $name) {
    if (!empty($_GET[$name])) {
        $params[$name] = (int) $_GET[$name];
    }
}

header('Location: '.api_get_path(WEB_PATH).'courses/assignments/pending'.(empty($params) ? '' : '?'.http_build_query($params)));
exit;
