<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the specific search fields in Vue. Should be removed before the next major version.
$fieldId = (int) ($_GET['field_id'] ?? 0);

header('Location: '.($fieldId > 0 ? '/admin/specific-search-field-edit/'.$fieldId : '/admin/specific-search-field-add'));

exit;
