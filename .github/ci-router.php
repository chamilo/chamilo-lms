<?php

/*
 * Router of PHP's built-in web server, for the CI jobs that do not need Apache (.github/workflows/database_beta.yml).
 * A file that exists under public/ (a static file, or a legacy page of public/main/) is served as it is; every other
 * URL goes to the Symfony front controller, as the rewrite rules of a real virtual host would do.
 *
 * CI only: never use it to serve a real platform.
 */

$root = realpath(__DIR__.'/../public');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$file = realpath($root.$path);

if (false !== $file && str_starts_with($file, $root.'/') && is_file($file)) {
    return false;
}
if (false !== $file && is_dir($file) && is_file($file.'/index.php')) {
    return false;
}

$_SERVER['SCRIPT_FILENAME'] = $root.'/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require $root.'/index.php';
