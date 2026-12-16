<?php

/* For license terms, see /license.txt */

/**
 * This script is included by main/admin/settings.lib.php and generally
 * includes things to execute in the main database (settings_current table).
 */
require_once __DIR__.'/config.php';
api_protect_admin_script();
BbbPlugin::create()->install();
