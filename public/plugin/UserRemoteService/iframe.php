<?php
/* For licensing terms, see /license.txt */

require_once __DIR__.'/config.php';

if (api_is_anonymous()) {
    api_not_allowed(true);
}

$plugin = UserRemoteServicePlugin::create();

if (!$plugin->isEnabled()) {
    api_not_allowed(true);
}

// A service reserved to other roles is refused like on redirect.php, not reported as misconfigured.
$service = $plugin->getService($plugin->getActiveServiceId());

if (null !== $service && !$plugin->isServiceAllowedToCurrentUser($service)) {
    api_not_allowed(true);
}

Display::display_header($plugin->get_title());

echo $plugin->getIFrame();

Display::display_footer();
