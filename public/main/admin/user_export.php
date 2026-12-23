<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

// Compatibility for bookmarks and external links. Export authorization and data live in Symfony.
header('Location: ../../admin/user-export', true, 303);

exit;
