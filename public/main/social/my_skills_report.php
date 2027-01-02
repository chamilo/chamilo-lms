<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the skills and to the general certificate of the user. Should be removed before the next major version.
header('Location: '.match ($_GET['a'] ?? '') {
    'has_custom_certificate' => '/certificates/general',
    'generate_custom_skill' => '/certificates/general.pdf',
    default => '/skill/my-skills',
});

exit;
