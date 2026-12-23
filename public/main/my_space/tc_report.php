<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the student's superior follow up in Vue. Should be removed before the next major version.
$language = $_GET['language'] ?? '';
$query = is_string($language) && '' !== $language ? '?'.http_build_query(['language' => $language]) : '';

header('Location: /reporting/admin/student-bosses'.$query);

exit;
