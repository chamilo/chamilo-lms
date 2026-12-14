<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use InvalidArgumentException;
use RuntimeException;

/** Read the full enrollment CSV before planning any changes. */
final class CourseUserImportFile
{
    public const int MAX_BYTES = 5 * 1024 * 1024;
    public const int MAX_ROWS = 5000;

    /**
     * @return list<array<string, string>>
     */
    public static function read(string $path): array
    {
        $size = filesize($path);
        if (false === $size || 0 === $size || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('The import file is empty or exceeds 5 MiB.');
        }
        $stream = fopen($path, 'rb');
        if (false === $stream) {
            throw new RuntimeException('Unable to read import file.');
        }

        try {
            // fgetcsv accepts unterminated quoted fields. Reject malformed quoting before
            // interpreting absent rows as removals, including malformed ignored columns.
            $contents = stream_get_contents($stream);
            if (false === $contents || !preg_match('//u', $contents) || str_contains($contents, "\0")) {
                throw new InvalidArgumentException('The import file contains invalid UTF-8 or binary data.');
            }
            self::validateQuoting(str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);
            unset($contents);
            rewind($stream);
            // Handle UTF-8 BOM even when the first header is quoted.
            if ("\xEF\xBB\xBF" !== fread($stream, 3)) {
                rewind($stream);
            }
            $headers = fgetcsv($stream, 0, ',', '"', '');
            if (false === $headers || \count($headers) > 256) {
                throw new InvalidArgumentException('Invalid import header.');
            }
            foreach ($headers as $header) {
                if (str_contains((string) $header, "\0")) {
                    throw new InvalidArgumentException('Empty, invalid or duplicate import field.');
                }
            }
            $headers = array_map(static fn (?string $value): string => trim((string) $value), $headers);
            $seen = [];
            foreach ($headers as $header) {
                if ('' === $header || is_numeric($header) || \strlen($header) > 255 || !preg_match('//u', $header) || str_contains($header, "\0") || isset($seen[strtolower($header)])) {
                    throw new InvalidArgumentException('Empty, invalid or duplicate import field.');
                }
                $seen[strtolower($header)] = true;
            }
            if (1 === \count($headers) && preg_match('/[;\t]/', $headers[0])) {
                throw new InvalidArgumentException('Course user imports require comma-separated CSV files.');
            }
            foreach (['UserName', 'CourseCode', 'Status'] as $required) {
                if (!\in_array($required, $headers, true)) {
                    throw new InvalidArgumentException('Missing required CSV column: '.$required.'.');
                }
            }
            $records = [];
            while (false !== ($values = fgetcsv($stream, 0, ',', '"', ''))) {
                if (\count($values) > \count($headers)) {
                    throw new InvalidArgumentException('A CSV record contains more values than its header.');
                }
                $values = array_map(static fn (?string $value): string => (string) $value, array_pad($values, \count($headers), ''));
                foreach ($values as $value) {
                    if (!preg_match('//u', $value) || str_contains($value, "\0")) {
                        throw new InvalidArgumentException('The import file contains invalid UTF-8 or binary data.');
                    }
                }
                // Retain blank records for accurate CSV record numbers.
                $records[] = array_combine($headers, $values);
                if (\count($records) > self::MAX_ROWS) {
                    throw new InvalidArgumentException('The import file contains more than 5000 enrollment records. Split the file into smaller batches.');
                }
            }

            return $records;
        } finally {
            fclose($stream);
        }
    }

    private static function validateQuoting(string $contents): void
    {
        // 0: field start, 1: unquoted, 2: quoted, 3: closing quote.
        $state = 0;
        $length = \strlen($contents);
        for ($index = 0; $index < $length; ++$index) {
            $character = $contents[$index];
            if (2 === $state) {
                if ('"' === $character) {
                    $state = 3;
                }

                continue;
            }
            if (3 === $state && '"' === $character) {
                $state = 2;

                continue;
            }
            if (',' === $character || "\n" === $character || ("\r" === $character && "\n" === ($contents[$index + 1] ?? ''))) {
                $state = 0;

                continue;
            }
            if (0 === $state && '"' === $character) {
                $state = 2;

                continue;
            }
            if (3 === $state || '"' === $character || "\r" === $character) {
                throw new InvalidArgumentException('Invalid CSV quoting or line ending.');
            }
            $state = 1;
        }
        if (2 === $state) {
            throw new InvalidArgumentException('Invalid CSV quoting or line ending.');
        }
    }
}
