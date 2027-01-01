<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the friends and the social groups in Vue. Should be removed before the next major version.
header('Location: '.('mygroups' === ($_GET['view'] ?? '') ? '/resources/usergroups?tab=mine' : '/resources/friends'));

exit;
