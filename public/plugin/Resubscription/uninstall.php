<?php

/* For licensing terms, see /license.txt */
/**
 * Initialization uninstall.
 *
 * @author Imanol Losada Oriol <imanol.losada@beeznest.com>
 */
require_once __DIR__.'/config.php';
api_protect_admin_script();

Resubscription::create()->uninstall();
