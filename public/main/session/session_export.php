<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the session export in Vue. Should be removed before the next major version.
$sessionId = (int) ($_GET['session_id'] ?? 0);

header('Location: /admin/session-export'.($sessionId > 0 ? '?session_id='.$sessionId : ''));

exit;
