<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use InvalidArgumentException;
use RuntimeException;

/** CSV identifiers are local to a single upload, never database identifiers. */
final class SkillCsvImportFile
{
    public const int MAX_BYTES = 5 * 1024 * 1024;
    public const int MAX_ROWS = 5000;

    /**
     * @return array{rows: list<array{id: int, parentId: int|null, title: string, description: string, record: int}>, fingerprint: string}
     */
    public static function read(string $path): array
    {
        $contents = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (false === $contents) {
            throw new RuntimeException('Unable to read import file.');
        }

        return ['rows' => self::parse($contents), 'fingerprint' => hash('sha256', $contents)];
    }

    /**
     * @return list<array{id: int, parentId: int|null, title: string, description: string, record: int}>
     */
    public static function parse(string $contents): array
    {
        if ('' === $contents || \strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The import file is empty or exceeds 5 MiB.');
        }
        if (1 !== preg_match('//u', $contents) || str_contains($contents, "\0")) {
            throw new InvalidArgumentException('The import file contains invalid UTF-8 or binary data.');
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        $offset = 0;
        $header = self::record($contents, $offset, 1);
        if (null === $header) {
            throw new InvalidArgumentException('Invalid import header.');
        }
        $header = array_map('trim', $header);
        if (1 === \count($header) && preg_match('/[;\t]/', $header[0])) {
            throw new InvalidArgumentException('Skill imports require comma-separated CSV files.');
        }
        if (\count($header) !== \count(array_unique($header)) || [] !== array_diff($header, ['id', 'parent_id', 'title', 'name', 'description'])
            || !\in_array('id', $header, true) || !\in_array('parent_id', $header, true)
            || (!\in_array('title', $header, true) && !\in_array('name', $header, true))) {
            throw new InvalidArgumentException('Invalid skill CSV header.');
        }
        $rows = [];
        $record = 1;
        while (null !== ($values = self::record($contents, $offset, ++$record))) {
            // Bound work even for files containing millions of empty records.
            if ($record > self::MAX_ROWS * 2 + 1) {
                throw new InvalidArgumentException('The import file contains too many CSV records.');
            }
            if ([''] === $values) {
                continue;
            }
            if (\count($values) !== \count($header)) {
                throw new InvalidArgumentException('A CSV record does not match its header.', $record);
            }
            $row = array_combine($header, $values);
            $id = self::identifier($row['id'], false, $record);
            $parent = self::identifier($row['parent_id'], true, $record);
            if (isset($rows[$id])) {
                throw new InvalidArgumentException('Duplicate skill ID in CSV file.', $record);
            }
            // The legacy importer accepts the name alias and gives it precedence.
            $title = UserExtraFieldFormService::sanitizePlainText($row['name'] ?? $row['title'] ?? '');
            $description = UserExtraFieldFormService::sanitizePlainText($row['description'] ?? '');
            if ('' === $title || \strlen($title) > 65535 || \strlen($description) > 65535) {
                throw new InvalidArgumentException('Invalid skill title or description.', $record);
            }
            $rows[$id] = ['id' => $id, 'parentId' => 0 === $parent ? null : $parent, 'title' => $title, 'description' => $description, 'record' => $record];
            if (\count($rows) > self::MAX_ROWS) {
                throw new InvalidArgumentException('The import file contains more than 5000 skill records.');
            }
        }
        if ([] === $rows) {
            throw new InvalidArgumentException('The import file contains no skills.');
        }

        return self::ordered($rows);
    }

    /**
     * @return list<string>|null
     */
    private static function record(string $contents, int &$offset, int $record): ?array
    {
        $length = \strlen($contents);
        if ($offset >= $length) {
            return null;
        }
        $values = [];
        while (true) {
            if (\count($values) >= 5) {
                throw new InvalidArgumentException('A CSV record does not match its header.', $record);
            }
            $value = '';
            if ($offset < $length && '"' === $contents[$offset]) {
                ++$offset;
                while (true) {
                    $end = strpos($contents, '"', $offset);
                    if (false === $end) {
                        throw new InvalidArgumentException('Invalid CSV quoting.', $record);
                    }
                    $value .= substr($contents, $offset, $end - $offset);
                    $offset = $end + 1;
                    if ($offset >= $length || '"' !== $contents[$offset]) {
                        break;
                    }
                    $value .= '"';
                    ++$offset;
                    if (\strlen($value) > 65535) {
                        throw new InvalidArgumentException('Invalid skill title or description.', $record);
                    }
                }
            } else {
                $size = $offset < $length ? strcspn($contents, ",\"\r\n", $offset) : 0;
                $value = substr($contents, $offset, $size);
                $offset += $size;
            }
            if (\strlen($value) > 65535) {
                throw new InvalidArgumentException('Invalid skill title or description.', $record);
            }
            $values[] = $value;
            if ($offset >= $length) {
                return $values;
            }
            $separator = $contents[$offset++];
            if (',' === $separator) {
                continue;
            }
            if ("\n" === $separator) {
                return $values;
            }
            if ("\r" === $separator && $offset < $length && "\n" === $contents[$offset]) {
                ++$offset;

                return $values;
            }

            throw new InvalidArgumentException('Invalid CSV quoting.', $record);
        }
    }

    private static function identifier(string $value, bool $allowTopLevel, int $record): int
    {
        $value = trim($value);
        if ($allowTopLevel && ('' === $value || '0' === $value)) {
            return 0;
        }
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) || (float) $value > 2147483647) {
            throw new InvalidArgumentException('Invalid skill or parent ID in CSV file.', $record);
        }

        return (int) $value;
    }

    /**
     * @param array<int, array{id: int, parentId: int|null, title: string, description: string, record: int}> $rows
     *
     * @return list<array{id: int, parentId: int|null, title: string, description: string, record: int}>
     */
    private static function ordered(array $rows): array
    {
        $children = [];
        $queue = [];
        foreach ($rows as $id => &$row) {
            $parent = $row['parentId'];
            // The bundled example uses 1 as an implicit root, with no row 1.
            if (1 === $parent && !isset($rows[1])) {
                $parent = $row['parentId'] = null;
            }
            if (null === $parent) {
                $queue[] = $id;
            } elseif (!isset($rows[$parent])) {
                throw new InvalidArgumentException('Unknown parent ID in CSV file.', $row['record']);
            } else {
                $children[$parent][] = $id;
            }
        }
        unset($row);
        $ordered = [];
        for ($index = 0; $index < \count($queue); ++$index) {
            $id = $queue[$index];
            $ordered[] = $rows[$id];
            foreach ($children[$id] ?? [] as $child) {
                $queue[] = $child;
            }
        }
        if (\count($ordered) !== \count($rows)) {
            $unresolved = array_diff_key($rows, array_fill_keys($queue, true));
            $first = reset($unresolved);

            throw new InvalidArgumentException('The CSV contains a cycle in the skill hierarchy.', $first['record']);
        }

        return $ordered;
    }
}
