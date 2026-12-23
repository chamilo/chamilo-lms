<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to my personal data in Vue. Should be removed before the next major version.
require_once __DIR__.'/../inc/global.inc.php';

api_block_anonymous_users();

if ('true' === api_get_setting('privacy.disable_gdpr')) {
    api_not_allowed(true);
}

header('Location: /resources/users/personal_data');

exit;
