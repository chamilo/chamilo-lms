<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the import of the learners of a session in Vue. Should be removed before the next major version.
$sessionId = (int) ($_GET['id_session'] ?? 0);

header('Location: /reporting/sessions'.($sessionId > 0 ? '/'.$sessionId.'/import-users' : ''));

exit;
