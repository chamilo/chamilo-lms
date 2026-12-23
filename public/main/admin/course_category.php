<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the course categories in Vue. Should be removed before the next major version.
$categoryId = (int) ($_GET['id'] ?? 0);
$action = $_GET['action'] ?? '';
$url = '/admin/course-categories';

if ('add' === $action) {
    $url .= '/new'.($categoryId > 0 ? '?parent='.$categoryId : '');
} elseif ($categoryId > 0) {
    $url .= '/'.$categoryId.('edit' === $action ? '/edit' : '');
}

header('Location: '.$url);

exit;
