<?php

/* For licensing terms, see /license.txt */

/**
 * Compatibility entry point for legacy password-recovery links.
 *
 * The request form now lives at the Vue SPA route /lost-password. Old links
 * containing reset + id still have to be processed here because previously
 * sent e-mails point to this script.
 */

require_once __DIR__.'/../inc/global.inc.php';

if ('false' === api_get_setting('allow_lostpassword')) {
    api_not_allowed(true);
}

if (!api_is_anonymous()) {
    header('Location: '.api_get_path(WEB_PATH));
    exit;
}

$reset = $_REQUEST['reset'] ?? '';
$userId = $_REQUEST['id'] ?? '';

if ($reset && $userId) {
    $messageText = Login::reset_password($reset, $userId, true);

    Display::addFlash(
        Display::return_message($messageText, 'info', false)
    );
    header('Location: '.api_get_path(WEB_PATH));
    exit;
}

header('Location: '.api_get_path(WEB_PATH).'lost-password?normal=1');
exit;
