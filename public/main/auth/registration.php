<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

/**
 * The registration form moved to the Vue page served at /register (see RegistrationController and
 * assets/vue/views/auth/RegisterForm.vue).
 *
 * This stub stays because links to this file are already out there (invitation e-mails contain
 * auth/registration.php?invitation=<hash>, direct course links, bookmarks). The query string is kept.
 */
$base = preg_replace('#/main/auth/registration\.php$#', '', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$query = (string) ($_SERVER['QUERY_STRING'] ?? '');
$target = rtrim((string) $base, '/').'/register'.('' !== $query ? '?'.$query : '');

// The query string can carry an invitation token: do not leak it through the Referer.
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Location: '.str_replace(["\r", "\n"], '', $target), true, 302);
exit;
