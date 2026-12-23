<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the history of an assessment in Vue. Should be removed before the next major version.
// GradebookRedirectController reads the course and the ids of the old address.
header('Location: /gradebook/redirect?'.http_build_query(['view' => 'history', 'kind' => 'evaluation'] + $_GET));

exit;
