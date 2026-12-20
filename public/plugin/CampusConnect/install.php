<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

require_once __DIR__.'/src/CampusConnectPlugin.php';

if (!api_is_platform_admin()) {
    api_not_allowed(true);
}
CampusConnectPlugin::create()->install();
