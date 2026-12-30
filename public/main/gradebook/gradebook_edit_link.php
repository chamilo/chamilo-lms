<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the assessments in Vue, where online activities are edited. Should be removed before the next major version.
// GradebookRedirectController reads the course and the category of the old address.
header('Location: /gradebook/redirect?'.http_build_query(['view' => 'overview'] + $_GET));

exit;
