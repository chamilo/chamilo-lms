<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

// Legacy CLI entry point. Do not expose installation-wide jobs over HTTP.
if ('cli' !== \PHP_SAPI) {
    http_response_code(403);
    exit;
}

// The core no longer ships this script. Preserve an explicitly installed local extension,
// but do not start a different notification job automatically on existing cron schedules.
$notificationScript = __DIR__.'/notification.php';
if (!is_file($notificationScript)) {
    fwrite(STDERR, "The legacy notification script is missing. Configure bin/console app:send-notifications instead.\n");
    exit(1);
}

error_log('[chamilo][cronjob] Starting cron jobs as process '.getmypid());
require_once $notificationScript;
error_log('[chamilo][cronjob] Ending cron jobs of process '.getmypid());
