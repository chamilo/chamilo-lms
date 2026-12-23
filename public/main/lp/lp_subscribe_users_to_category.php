<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the learning path category subscriptions in Vue. Should be removed before the next major version.
// The controller checks the course and builds the final address.
header('Location: lp_controller.php?'.http_build_query(['action' => 'add_users_to_category'] + $_GET));

exit;
