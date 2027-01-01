<?php
/* For licensing terms, see /license.txt */

require_once __DIR__.'/config.php';

// Platform-wide: a service created here is visible to every matching user, including other
// platform admins, so only a platform admin (not a session admin, whose authority is scoped to
// their own sessions) may manage it - passing true as the first argument here used to let
// session admins through too.
api_protect_admin_script();

$plugin = UserRemoteServicePlugin::create();

Display::display_header($plugin->get_title());

echo $plugin->getCreationForm()->returnForm();

echo $plugin->getDeletionForm()->returnForm();

echo $plugin->getServiceHTMLTable();

Display::display_footer();
