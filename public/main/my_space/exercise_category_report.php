<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the report on the exercise categories in Vue. Should be removed before the next major version.
$query = http_build_query(array_filter([
    'courseId' => (int) ($_GET['course_id'] ?? 0),
    'exerciseId' => (int) ($_GET['exercise_id'] ?? 0),
    'startDate' => is_string($_GET['start_date'] ?? null) ? $_GET['start_date'] : '',
]));

header('Location: /reporting/admin/exercise-categories'.('' === $query ? '' : '?'.$query));

exit;
