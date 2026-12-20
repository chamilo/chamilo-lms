<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

// Keep old bookmarks working; authorization and imports are handled by Symfony.
header('Location: ../../admin/user-update-import', true, 303);

exit;
