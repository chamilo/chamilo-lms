<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the teachers that the user follows in Vue. Should be removed before the next major version.
$query = http_build_query(array_filter([
    'keyword' => is_string($_GET['keyword'] ?? null) ? $_GET['keyword'] : null,
    'active' => isset($_GET['active']) ? (int) $_GET['active'] : null,
    'sleepingDays' => (int) ($_GET['sleeping_days'] ?? 0) ?: null,
], static fn (mixed $value): bool => null !== $value && '' !== $value));

header('Location: /reporting/teachers'.('' === $query ? '' : '?'.$query));

exit;
