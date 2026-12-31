<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the messages between a learner and another user in Vue. Should be removed before the next major version.
$userId = (int) ($_GET['from_user'] ?? 0);
$contactId = (int) ($_GET['to_user'] ?? 0);

if ($userId <= 0) {
    header('Location: /reporting/learners');

    exit;
}

header('Location: /reporting/learners/'.$userId.($contactId > 0 ? '/conversations/'.$contactId : ''));

exit;
