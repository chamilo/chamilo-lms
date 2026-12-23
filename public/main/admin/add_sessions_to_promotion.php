<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the promotion sessions in Vue. Should be removed before the next major version.
$promotionId = (int) ($_GET['id'] ?? 0);

header('Location: '.($promotionId > 0 ? '/admin/promotions/'.$promotionId.'/operations' : '/admin/promotions'));

exit;
