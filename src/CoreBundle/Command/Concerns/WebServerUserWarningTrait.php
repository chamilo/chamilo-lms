<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command\Concerns;

use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * For commands that create or rewrite files the web server must keep reading and writing
 * (var/upload/resource, public/img, ...): warn when they are run as another user than the
 * one owning that directory, which the web server created. The user's name is not hard-coded
 * (www-data, apache, httpd, nginx...), it is read from the directory itself.
 */
trait WebServerUserWarningTrait
{
    protected function warnIfNotWebServerUser(SymfonyStyle $io, string $projectDir, string $commandName): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('posix_getpwuid')) {
            return;
        }

        $uploadDir = $projectDir.'/var/upload/resource';
        $ownerId = is_dir($uploadDir) ? fileowner($uploadDir) : false;
        if (false === $ownerId || $ownerId === posix_geteuid()) {
            return;
        }

        $owner = posix_getpwuid($ownerId)['name'] ?? (string) $ownerId;
        $current = posix_getpwuid(posix_geteuid())['name'] ?? (string) posix_geteuid();

        $io->warning([
            \sprintf('You are running as "%s", but %s belongs to "%s", which is most likely the web server user.', $current, $uploadDir, $owner),
            'Files created or rewritten by this command would then be owned by "'.$current.'" and the web server may not be able to read or update them.',
            \sprintf('Prefer: sudo -u %s php bin/console %s', $owner, $commandName),
        ]);
    }
}
