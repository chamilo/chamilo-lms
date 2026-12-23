<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the results of an evaluation in Vue. Should be removed before the next major version.
// GradebookRedirectController reads the course and the ids of the old address.
header('Location: /gradebook/redirect?'.http_build_query(['view' => 'evaluation-results'] + $_GET));

exit;
