<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const SCANDIR_SORT_NONE;

/**
 * Measures the disk space used by the files of the portal (the var/ directory).
 */
final readonly class DiskUsageHelper
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var')]
        private string $varDir
    ) {}

    /**
     * Returns the space used, in bytes. Symbolic links are followed, as var/upload is often a link to another volume.
     * Each file is counted once, however many links lead to it. Unreadable directories are skipped.
     */
    public function getUsedBytes(): int
    {
        $bytes = 0;
        $seen = [];
        $pending = [$this->varDir];

        while (null !== $path = array_pop($pending)) {
            // Files may disappear during the scan, and links may be broken
            $stat = @stat($path);
            if (false === $stat) {
                continue;
            }

            // Some Windows file systems have no inode number
            $id = $stat['ino'] ?: (string) realpath($path);
            if (isset($seen[$stat['dev']][$id])) {
                continue;
            }
            $seen[$stat['dev']][$id] = true;

            // Allocated space like "du" does, or the file size where the system does not tell (-1 on Windows)
            $bytes += $stat['blocks'] >= 0 ? $stat['blocks'] * 512 : $stat['size'];

            if (is_dir($path)) {
                foreach (@scandir($path, SCANDIR_SORT_NONE) ?: [] as $name) {
                    if ('.' !== $name && '..' !== $name) {
                        $pending[] = $path.'/'.$name;
                    }
                }
            }
        }

        return $bytes;
    }
}
