<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

// Keep old bookmarks working; authorization and creation are handled by Symfony.
header('Location: ../../admin/course-add', true, 303);

exit;
