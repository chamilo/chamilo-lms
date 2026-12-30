<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Helpers\XmlEscaper;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use SimpleXMLElement;

use const LIBXML_NONET;

/** Validate session exchange records and explicitly enabled XML resource definitions. */
final class SessionExchangeFile
{
    public const int MAX_BYTES = 5 * 1024 * 1024;
    public const int MAX_SESSIONS = 200;
    public const int MAX_RELATIONS = 10000;
    public const array COLUMNS = [
        'SessionName', 'Tutor', 'DateStart', 'DateEnd', 'Visibility', 'SessionCategory', 'Users', 'Courses',
        'VisibilityAfterExpiration', 'DisplayStartDate', 'DisplayEndDate', 'TutorStartDate', 'TutorEndDate',
        'Duration', 'GeneralTutors', 'SessionDescription', 'Classes',
    ];
    private const array EXTRA_COLUMNS = ['Coach', 'CoachStartDate', 'CoachEndDate'];

    public static function read(string $path, string $format): array
    {
        return self::readDocument($path, $format)['records'];
    }

    public static function readDocument(string $path, string $format, bool $allowResources = false): array
    {
        $contents = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (false === $contents || '' === $contents || \strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The import file is empty or exceeds 5 MiB.');
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        // The original XML sample declares ISO-8859-1. Normalize it before parsing.
        if ('xml' === $format && preg_match('/^<\?xml[^?]*encoding\s*=\s*["\']ISO-8859-1["\']/i', $contents)) {
            $converted = iconv('ISO-8859-1', 'UTF-8', $contents);
            if (false === $converted) {
                throw new InvalidArgumentException('XML document is not valid');
            }
            $contents = preg_replace('/(^<\?xml[^?]*encoding\s*=\s*["\'])ISO-8859-1/i', '$1UTF-8', $converted, 1);
        }
        if ('xml' === $format && preg_match('/^<\?xml[^?]*encoding\s*=\s*["\']([^"\']+)["\']/i', $contents, $encoding)
            && !\in_array(strtoupper($encoding[1]), ['UTF-8', 'UTF8'], true)) {
            throw new InvalidArgumentException('XML document is not valid');
        }
        if (!preg_match('//u', $contents) || str_contains($contents, "\0")) {
            throw new InvalidArgumentException('The import file contains invalid UTF-8 or binary data.');
        }
        $definitions = ['users' => [], 'courses' => []];
        $rows = match ($format) {
            'csv' => self::csv($contents),
            'xml' => self::xml($contents, $definitions, $allowResources),
            default => throw new InvalidArgumentException('Invalid format'),
        };
        if ([] === $rows || \count($rows) > self::MAX_SESSIONS) {
            throw new InvalidArgumentException('The import file must contain between 1 and 200 sessions.');
        }
        $seen = [];
        $relations = 0;
        foreach ($rows as &$row) {
            $row['provided'] = array_keys($row['fields']);
            $row['fields'] = self::normalize($row['fields']);
            $row['classes'] = self::split($row['fields']['Classes'] ?? '', '|');
            $name = $row['fields']['SessionName'];
            if (isset($seen[strtolower($name)])) {
                throw new InvalidArgumentException('Duplicate session name in the import file.');
            }
            $seen[strtolower($name)] = true;
            $row['users'] = array_values(array_unique($row['users']));
            $row['coaches'] = array_values(array_unique($row['coaches']));
            $codes = [];
            $sessionUsers = $row['users'];
            foreach ($row['courses'] as &$course) {
                if ('' === $course['code'] || isset($codes[strtolower($course['code'])])) {
                    throw new InvalidArgumentException('Duplicate or invalid course code in the import file.');
                }
                $codes[strtolower($course['code'])] = true;
                $course['users'] = array_values(array_unique($course['users'] ?? $sessionUsers));
                $course['coaches'] = array_values(array_unique($course['coaches']));
                $row['users'] = array_values(array_unique(array_merge($row['users'], $course['users'])));
                $relations += 1 + \count($course['users']) + \count($course['coaches']);
            }
            unset($course);
            $relations += \count($row['users']) + \count($row['coaches']) + \count($row['classes']);
            if ($relations > self::MAX_RELATIONS) {
                throw new InvalidArgumentException('The import file exceeds 10000 relationship records.');
            }
        }
        unset($row);

        return ['records' => $rows, ...$definitions];
    }

    private static function csv(string $contents): array
    {
        self::validateQuoting($contents);
        $stream = fopen('php://temp', 'w+b');
        if (false === $stream) {
            throw new RuntimeException('Unable to open import stream.');
        }
        self::write($stream, $contents);
        rewind($stream);

        try {
            $headers = fgetcsv($stream, 0, ',', '"', '');
            $headers = \is_array($headers) ? array_map(static fn ($v) => trim((string) $v), $headers) : [];
            if (\count($headers) !== \count(array_unique($headers)) || array_diff(['SessionName', 'DateStart', 'DateEnd'], $headers)) {
                throw new InvalidArgumentException('Invalid import header.');
            }
            if (array_diff($headers, array_merge(self::COLUMNS, self::EXTRA_COLUMNS))) {
                throw new InvalidArgumentException('The import file contains unsupported fields.');
            }
            $rows = [];
            while (false !== ($values = fgetcsv($stream, 0, ',', '"', ''))) {
                if ([null] === $values) {
                    continue;
                }
                if (\count($values) !== \count($headers)) {
                    throw new InvalidArgumentException('A CSV record does not match its header.');
                }
                $fields = array_combine($headers, $values);
                $users = self::split((string) ($fields['Users'] ?? ''), '|');
                $coaches = self::split((string) ($fields['GeneralTutors'] ?? $fields['Tutor'] ?? $fields['Coach'] ?? ''), '|');
                $courses = [];
                foreach (array_filter(array_map('trim', explode('|', (string) ($fields['Courses'] ?? ''))), 'strlen') as $item) {
                    if (!preg_match('/^([^\[\]]+)(?:\[([^\[\]]*)\]\[([^\[\]]*)\])?$/D', $item, $match)) {
                        throw new InvalidArgumentException('Invalid course subscription format.');
                    }
                    $courses[] = ['code' => trim($match[1]), 'coaches' => self::split($match[2] ?? '', ','), 'users' => isset($match[3]) ? self::split($match[3], ',') : null];
                }
                $hasUsers = \array_key_exists('Users', $fields);
                $hasCoaches = \array_key_exists('Tutor', $fields) || \array_key_exists('Coach', $fields) || \array_key_exists('GeneralTutors', $fields);
                unset($fields['Users'], $fields['Courses'], $fields['Tutor'], $fields['Coach'], $fields['GeneralTutors']);
                $rows[] = compact('fields', 'users', 'coaches', 'courses', 'hasUsers', 'hasCoaches');
                if (\count($rows) > self::MAX_SESSIONS) {
                    throw new InvalidArgumentException('The import file must contain between 1 and 200 sessions.');
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private static function xml(#[SensitiveParameter] string $contents, array &$definitions, bool $allowResources): array
    {
        // Never expand external entities or XInclude. Resource definitions are opt-in.
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $contents)) {
            throw new InvalidArgumentException('XML document is not valid');
        }
        $previous = libxml_use_internal_errors(true);

        try {
            $root = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (false === $root || 'Sessions' !== $root->getName() || $root->getDocNamespaces(true) || \count($root->attributes())) {
            throw new InvalidArgumentException('XML document is not valid');
        }
        $rows = [];
        $sections = [];
        foreach ($root->children() as $node) {
            $section = $node->getName();
            if (\in_array($section, ['Users', 'Courses'], true)) {
                if (!$allowResources || isset($sections[$section]) || \count($node->attributes())) {
                    throw new InvalidArgumentException('XML resource creation must be explicitly enabled.');
                }
                $sections[$section] = true;
                $definitions[strtolower($section)] = self::definitions($node, $section);

                continue;
            }
            if ('Session' !== $node->getName() || \count($node->attributes())) {
                throw new InvalidArgumentException('XML resource definitions require the legacy importer.');
            }
            $fields = [];
            $users = [];
            $coaches = [];
            $explicitCoaches = [];
            $courses = [];
            foreach ($node->children() as $key => $child) {
                if ('Course' === $key) {
                    $course = ['code' => '', 'coaches' => [], 'users' => []];
                    $seen = [];
                    $explicitCourseCoaches = [];
                    if (\count($child->attributes())) {
                        throw new InvalidArgumentException('XML document is not valid');
                    }
                    foreach ($child->children() as $courseKey => $value) {
                        $text = self::xmlText($value);
                        if ('User' === $courseKey) {
                            $course['users'][] = $text;
                        } elseif ('CourseTutor' === $courseKey) {
                            $explicitCourseCoaches[] = $text;
                        } elseif ('CourseCode' === $courseKey && !isset($seen['code'])) {
                            $course['code'] = $text;
                            $seen['code'] = true;
                        } elseif (\in_array($courseKey, ['Tutor', 'Coach'], true) && !isset($seen['coach'])) {
                            $course['coaches'] = self::split($text, ',');
                            $seen['coach'] = true;
                        } else {
                            throw new InvalidArgumentException('XML document is not valid');
                        }
                    }
                    if ([] !== $explicitCourseCoaches) {
                        $course['coaches'] = $explicitCourseCoaches;
                    }
                    $courses[] = $course;
                } elseif ('GeneralTutor' === $key) {
                    $explicitCoaches[] = self::xmlText($child);
                } elseif ('User' === $key) {
                    $users[] = self::xmlText($child);
                } elseif (\in_array($key, array_diff(array_merge(self::COLUMNS, self::EXTRA_COLUMNS), ['Users', 'Courses']), true) && !\array_key_exists($key, $fields)) {
                    $fields[$key] = self::xmlText($child);
                } else {
                    throw new InvalidArgumentException('XML document is not valid');
                }
            }
            $coaches = $explicitCoaches ?: self::split($fields['GeneralTutors'] ?? $fields['Tutor'] ?? $fields['Coach'] ?? '', '|');
            $hasUsers = true;
            $hasCoaches = [] !== $explicitCoaches || \array_key_exists('Tutor', $fields) || \array_key_exists('Coach', $fields) || \array_key_exists('GeneralTutors', $fields);
            unset($fields['Tutor'], $fields['Coach'], $fields['GeneralTutors']);
            $rows[] = compact('fields', 'users', 'coaches', 'courses', 'hasUsers', 'hasCoaches');
            if (\count($rows) > self::MAX_SESSIONS) {
                throw new InvalidArgumentException('The import file must contain between 1 and 200 sessions.');
            }
        }

        return $rows;
    }

    private static function definitions(#[SensitiveParameter] SimpleXMLElement $section, string $kind): array
    {
        $user = 'Users' === $kind;
        $allowed = $user
            ? ['Username', 'Lastname', 'Firstname', 'Password', 'Email', 'OfficialCode', 'Phone', 'Status']
            : ['CourseCode', 'CourseTeacher', 'CourseLanguage', 'CourseTitle', 'CourseDescription'];
        $key = $user ? 'Username' : 'CourseCode';
        $rows = [];
        $seen = [];
        foreach ($section->children() as $node) {
            if ($node->getName() !== ($user ? 'User' : 'Course') || \count($node->attributes())) {
                throw new InvalidArgumentException('XML document is not valid');
            }
            $row = [];
            foreach ($node->children() as $name => $value) {
                if (!\in_array($name, $allowed, true) || \array_key_exists($name, $row)) {
                    throw new InvalidArgumentException('XML document is not valid');
                }
                // Password whitespace is significant. Never expose it in diagnostics.
                $text = self::xmlText($value);
                $row[$name] = 'Password' === $name ? (string) $value : $text;
                if (\strlen($row[$name]) > ('CourseDescription' === $name ? 60000 : ('Password' === $name ? 4096 : 1024))) {
                    throw new InvalidArgumentException('Invalid format');
                }
            }
            $identifier = $row[$key] ?? '';
            $canonical = strtolower($identifier);
            if ('' === $identifier || isset($seen[$canonical]) || \count($rows) >= self::MAX_SESSIONS) {
                throw new InvalidArgumentException('Invalid or duplicate XML resource definition.');
            }
            $seen[$canonical] = true;
            $rows[] = $row;
        }

        return $rows;
    }

    private static function xmlText(SimpleXMLElement $node): string
    {
        if (\count($node->children()) || \count($node->attributes())) {
            throw new InvalidArgumentException('XML document is not valid');
        }

        return trim((string) $node);
    }

    private static function normalize(array $fields): array
    {
        if (array_diff(['SessionName', 'DateStart', 'DateEnd'], array_keys($fields))) {
            throw new InvalidArgumentException('Invalid import header.');
        }
        $fields = array_map(static fn ($v) => trim((string) $v), $fields);
        if ('' === $fields['SessionName'] || '0' === $fields['SessionName'] || \strlen($fields['SessionName']) > 600 || preg_match('/[\x00-\x1f<>]/', $fields['SessionName'])) {
            throw new InvalidArgumentException('Invalid session name.');
        }
        if (\strlen($fields['SessionDescription'] ?? '') > 60000) {
            throw new InvalidArgumentException('Invalid format');
        }
        if (\strlen($fields['Classes'] ?? '') > 60000) {
            throw new InvalidArgumentException('Invalid format');
        }
        $fields['TutorStartDate'] = $fields['TutorStartDate'] ?? $fields['CoachStartDate'] ?? $fields['DateStart'];
        $fields['TutorEndDate'] = $fields['TutorEndDate'] ?? $fields['CoachEndDate'] ?? $fields['DateEnd'];
        $fields['DisplayStartDate'] = $fields['DisplayStartDate'] ?? $fields['DateStart'];
        $fields['DisplayEndDate'] = $fields['DisplayEndDate'] ?? $fields['DateEnd'];
        foreach ([['DateStart', 'DateEnd'], ['DisplayStartDate', 'DisplayEndDate'], ['TutorStartDate', 'TutorEndDate']] as [$start, $end]) {
            $fields[$start] = self::date($fields[$start], false);
            $fields[$end] = self::date($fields[$end], true);
            if ('' !== $fields[$start] && '' !== $fields[$end] && $fields[$start] >= $fields[$end]) {
                throw new InvalidArgumentException('Start date must be before the end date');
            }
        }
        $fields['Duration'] = self::number($fields['Duration'] ?? '', 0, 2147483647);
        if ($fields['Duration'] > 0 && array_filter(array_intersect_key($fields, array_flip(['DateStart', 'DateEnd', 'DisplayStartDate', 'DisplayEndDate', 'TutorStartDate', 'TutorEndDate'])))) {
            throw new InvalidArgumentException('Duration and fixed dates cannot be imported together.');
        }
        $fields['SessionCategory'] = self::number($fields['SessionCategory'] ?? '', 0, 2147483647);
        $fields['Visibility'] = match ($fields['VisibilityAfterExpiration'] ?? '') {
            'read_only' => 1,
            'accessible' => 2,
            'not_accessible' => 3,
            '' => self::number($fields['Visibility'] ?? '', 2, 4),
            default => throw new InvalidArgumentException('Invalid format'),
        };
        if (!\in_array($fields['Visibility'], [1, 2, 3, 4], true)) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $fields;
    }

    private static function number(string $value, int $default, int $max): int
    {
        if ('' === $value) {
            return $default;
        }
        if (!ctype_digit($value) || \strlen($value) > 10 || (int) $value > $max) {
            throw new InvalidArgumentException('Invalid format');
        }

        return (int) $value;
    }

    private static function date(string $value, bool $end): string
    {
        if ('' === $value) {
            return '';
        }
        $value = str_replace(['/', 'T'], ['-', ' '], $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $value .= $end ? ' 23:59:59' : ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $value)) {
            $value .= ':00';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d H:i:s') !== $value || (int) substr($value, 0, 4) < 1000) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $value;
    }

    private static function split(string $value, string $separator): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode($separator, $value)), 'strlen')));
    }

    private static function validateQuoting(string $contents): void
    {
        $state = 0;
        for ($index = 0, $length = \strlen($contents); $index < $length; ++$index) {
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

    public static function flatRow(array $record): array
    {
        $fields = $record['fields'];
        foreach (array_merge($record['users'], $record['coaches']) as $name) {
            self::assertDelimitedValue($name);
        }
        $courses = [];
        foreach ($record['courses'] as $course) {
            self::assertDelimitedValue($course['code']);
            foreach (array_merge($course['users'], $course['coaches']) as $name) {
                self::assertDelimitedValue($name);
            }
            $courses[] = $course['code'].'['.implode(',', $course['coaches']).']['.implode(',', $course['users']).']';
        }
        $fields['Tutor'] = $record['coaches'][0] ?? '';
        $fields['GeneralTutors'] = implode('|', $record['coaches']);
        $fields['Users'] = implode('|', $record['users']);
        $fields['Courses'] = implode('|', $courses);

        return array_map(static fn ($key) => (string) ($fields[$key] ?? ''), self::COLUMNS);
    }

    private static function assertDelimitedValue(string $value): void
    {
        if (preg_match('/[|,\[\]\r\n]/', $value)) {
            throw new InvalidArgumentException('A username or course code cannot be represented in CSV. Use XML instead.');
        }
    }

    public static function writeCsv($stream, iterable $records): void
    {
        if (false === fputcsv($stream, self::COLUMNS, ',', '"', '')) {
            throw new RuntimeException('Unable to write export file.');
        }
        foreach ($records as $record) {
            $row = self::flatRow($record);
            // Do not silently prefix identifiers: that would break a later import. XML preserves raw values.
            if (CsvFormulaEscaper::escapeRow($row) !== $row) {
                throw new InvalidArgumentException('A field cannot be represented safely in CSV. Use XML instead.');
            }
            if (false === fputcsv($stream, $row, ',', '"', '')) {
                throw new RuntimeException('Unable to write export file.');
            }
        }
    }

    public static function writeXml($stream, iterable $records): void
    {
        self::write($stream, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Sessions>\n");
        foreach ($records as $record) {
            self::write($stream, "  <Session>\n");
            $fields = $record['fields'];
            $fields['Tutor'] = $record['coaches'][0] ?? '';
            // Keep the legacy Tutor field and include explicit entries for lossless modern round-trips.
            $fields['GeneralTutors'] = implode('|', $record['coaches']);
            foreach (array_diff(self::COLUMNS, ['Users', 'Courses']) as $key) {
                self::element($stream, $key, (string) ($fields[$key] ?? ''), 4);
            }
            foreach ($record['coaches'] as $username) {
                self::element($stream, 'GeneralTutor', $username, 4);
            }
            foreach ($record['users'] as $username) {
                self::element($stream, 'User', $username, 4);
            }
            foreach ($record['courses'] as $course) {
                self::write($stream, "    <Course>\n");
                self::element($stream, 'CourseCode', $course['code'], 6);
                self::element($stream, 'Tutor', implode(',', $course['coaches']), 6);
                foreach ($course['coaches'] as $username) {
                    self::element($stream, 'CourseTutor', $username, 6);
                }
                foreach ($course['users'] as $username) {
                    self::element($stream, 'User', $username, 6);
                }
                self::write($stream, "    </Course>\n");
            }
            self::write($stream, "  </Session>\n");
        }
        self::write($stream, "</Sessions>\n");
    }

    private static function element($stream, string $key, string $value, int $indent): void
    {
        self::write($stream, str_repeat(' ', $indent).'<'.$key.'>'.XmlEscaper::text($value).'</'.$key.">\n");
    }

    private static function write($stream, string $value): void
    {
        if (\strlen($value) !== fwrite($stream, $value)) {
            throw new RuntimeException('Unable to write exchange file.');
        }
    }

    public static function writeXlsx(string $path, iterable $records): void
    {
        $rows = (static function () use ($records): iterable {
            foreach ($records as $record) {
                $row = self::flatRow($record);
                foreach ($row as $value) {
                    if (mb_strlen($value) > 32767) {
                        throw new InvalidArgumentException('Excel cell limit exceeded. Use CSV instead.');
                    }
                }

                yield $row;
            }
        })();
        UserExportFile::writeXlsx($path, self::COLUMNS, $rows, true);
    }
}
