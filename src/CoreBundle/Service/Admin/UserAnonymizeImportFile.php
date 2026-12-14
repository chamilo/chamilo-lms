<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use InvalidArgumentException;

/** Read a bounded plain-text list, preserving line numbers and reporting duplicates. */
final class UserAnonymizeImportFile
{
    /**
     * @return list<array{line: int, username: string, duplicate: bool}>
     */
    public static function read(string $path): array
    {
        $size = filesize($path);
        if (false === $size || 0 === $size || $size > UserImportFile::MAX_BYTES) {
            throw new InvalidArgumentException('The import file is empty or exceeds 5 MiB.');
        }
        $contents = file_get_contents($path);
        if (false === $contents) {
            throw new InvalidArgumentException('Could not read file.');
        }

        return self::parse($contents);
    }

    /**
     * @return list<array{line: int, username: string, duplicate: bool}>
     */
    public static function parse(string $contents): array
    {
        if (\strlen($contents) > UserImportFile::MAX_BYTES) {
            throw new InvalidArgumentException('The import file is empty or exceeds 5 MiB.');
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (1 !== preg_match('//u', $contents) || 1 === preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $contents)) {
            throw new InvalidArgumentException('Invalid username list. Use UTF-8 text with one username per line.');
        }
        // Bound physical lines too, so a small file of newline characters cannot
        // allocate millions of array entries before the non-empty row limit.
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $contents), 20001);
        if (\count($lines) > 20000) {
            throw new InvalidArgumentException('The import file contains too many lines. Split the file into smaller batches.');
        }
        $rows = [];
        $seen = [];
        foreach ($lines as $index => $line) {
            $username = trim($line);
            if ('' === $username) {
                continue;
            }
            if (1 !== preg_match('/\A.{1,255}\z/usD', $username)) {
                throw new InvalidArgumentException('Invalid username list. Use UTF-8 text with one username per line.');
            }
            $key = $username;
            $rows[] = ['line' => $index + 1, 'username' => $username, 'duplicate' => isset($seen[$key])];
            $seen[$key] = true;
            if (\count($rows) > UserImportFile::MAX_ROWS) {
                throw new InvalidArgumentException('The import file contains more than 5000 users. Split the file into smaller batches.');
            }
        }
        if ([] === $rows) {
            throw new InvalidArgumentException('The import file contains no users.');
        }

        return $rows;
    }
}
