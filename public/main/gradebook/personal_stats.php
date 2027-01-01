<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the assessments of the current user in Vue. Should be removed before the next major version.
// GradebookRedirectController reads the course and the ids of the old address.
header('Location: /gradebook/redirect?'.http_build_query(['view' => 'personal'] + array_diff_key($_GET, ['userId' => 1, 'user_id' => 1, 'user' => 1])));

exit;
