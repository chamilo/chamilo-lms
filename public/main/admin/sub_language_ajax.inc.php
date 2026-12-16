<?php
/* For licensing terms, see /license.txt */

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
api_protect_admin_script();

// The old filename-based write endpoint is retired. Reload the modern editor.
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['success' => false, 'error' => get_lang('Please reload the page.')]);
exit;
