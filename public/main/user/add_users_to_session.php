<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the subscription of users by the tutor of a session in Vue. Should be removed before the next major version.
$sessionId = (int) ($_GET['id_session'] ?? 0);
header('Location: /course-sessions'.($sessionId > 0 ? '/'.$sessionId.'/users?view=available' : ''));

exit;
