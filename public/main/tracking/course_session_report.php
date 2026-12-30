<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the results of a session in Vue. Should be removed before the next major version.
$sessionId = (int) ($_REQUEST['session_id'] ?? 0);

header('Location: /reporting/admin/session-results'.($sessionId > 0 ? '?sessionId='.$sessionId : ''));

exit;
