<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the promotions in Vue. Should be removed before the next major version.
$promotionId = (int) ($_GET['id'] ?? 0);
$action = $_GET['action'] ?? '';
$url = '/admin/promotions';

if ('add' === $action) {
    $url .= '/add';
} elseif ('edit' === $action && $promotionId > 0) {
    $url .= '/'.$promotionId.'/edit';
}

header('Location: '.$url);

exit;
