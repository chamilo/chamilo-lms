<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the reports in Vue. Should be removed before the next major version.
header('Location: /reporting'.('yourstudents' === ($_GET['display'] ?? '') ? '/learners' : ''));

exit;
