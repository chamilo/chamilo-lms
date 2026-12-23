<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the course edition in Vue. Should be removed before the next major version.
$courseId = (int) ($_GET['id'] ?? 0);
$view = 'catalogue_access' === ($_GET['view'] ?? '') ? '?view=catalogue_access' : '';

header('Location: '.($courseId > 0 ? '/admin/course-edit/'.$courseId.$view : '/admin/course-list'));

exit;
