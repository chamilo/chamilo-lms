<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;

use const LIBXML_NONET;
use const XML_CDATA_SECTION_NODE;
use const XML_TEXT_NODE;

/** Parse the complete upload before creating any account. */
final class UserImportFile
{
    public const int MAX_BYTES = 5 * 1024 * 1024;
    public const int MAX_ROWS = 5000;
    private const int MAX_COLUMNS = 256;

    /**
     * @return list<array<string, string>>
     */
    public static function read(string $path, string $format, bool $update = false): array
    {
        $size = filesize($path);
        if (false === $size || 0 === $size || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('The import file is empty or exceeds 5 MiB.');
        }
        $rows = match ($format) {
            'csv' => self::csv($path, $update),
            'xml' => self::xml($path),
            default => throw new InvalidArgumentException('Invalid format'),
        };
        if ([] === $rows) {
            throw new InvalidArgumentException('The import file contains no users.');
        }

        if ($update) {
            foreach ($rows as $row) {
                if (!isset($row['UserName']) || '' === trim($row['UserName'])) {
                    throw new InvalidArgumentException('Required field: UserName');
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, string>>
     */
    private static function csv(string $path, bool $update): array
    {
        $stream = fopen($path, 'rb');
        if (false === $stream) {
            throw new RuntimeException('Unable to read import file.');
        }

        try {
            // Remove the BOM before reading CSV, including a quoted first header.
            if ("\xEF\xBB\xBF" !== fread($stream, 3)) {
                rewind($stream);
            }
            $start = ftell($stream);
            $separator = ',';
            $headers = fgetcsv($stream, 0, $separator, '"', '');
            if ($update && false !== $headers && !\in_array('UserName', array_map(static fn (?string $value): string => trim((string) $value), $headers), true)) {
                fseek($stream, (int) $start);
                $separator = ';';
                $headers = fgetcsv($stream, 0, $separator, '"', '');
            }
            if (false === $headers) {
                throw new InvalidArgumentException('Invalid format');
            }
            $headers = array_map(static fn (?string $value): string => trim((string) $value), $headers);
            self::validateHeaders($headers);
            if ($update && !\in_array('UserName', $headers, true)) {
                throw new InvalidArgumentException('Required field: UserName');
            }
            if (!$update && !\in_array('LastName', $headers, true)) {
                throw new InvalidArgumentException('CSV requires a comma-separated header containing LastName.');
            }
            $rows = [];
            while (false !== ($values = fgetcsv($stream, 0, $separator, '"', ''))) {
                if ([null] === $values) {
                    continue;
                }
                if (\count($values) > \count($headers)) {
                    throw new InvalidArgumentException('A CSV record contains more values than its header.');
                }
                // In an update, missing trailing columns must not overwrite existing values.
                $values = array_map(static fn (?string $value): string => (string) $value, $update ? $values : array_pad($values, \count($headers), ''));
                $rows[] = self::validateRow(array_combine(\array_slice($headers, 0, \count($values)), $values));
                self::checkCount($rows);
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private static function xml(string $path): array
    {
        $document = new DOMDocument();
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $document->validateOnParse = false;
        $old = libxml_use_internal_errors(true);

        try {
            // No entity expansion, DTD loading, XInclude or network access.
            if (!$document->load($path, LIBXML_NONET) || null !== $document->doctype) {
                throw new InvalidArgumentException('Invalid XML import file. DTDs are not allowed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        $root = $document->documentElement;
        if (!$root instanceof DOMElement || 'Contacts' !== $root->tagName || null !== $root->namespaceURI) {
            throw new InvalidArgumentException('XML requires a Contacts root element.');
        }
        $rows = [];
        foreach ($root->childNodes as $contact) {
            if (!$contact instanceof DOMElement) {
                continue;
            }
            if ('Contact' !== $contact->tagName || null !== $contact->namespaceURI) {
                throw new InvalidArgumentException('XML requires Contact elements.');
            }
            $row = [];
            foreach ($contact->childNodes as $field) {
                if (!$field instanceof DOMElement) {
                    continue;
                }
                if (isset($row[$field->tagName]) || null !== $field->namespaceURI) {
                    throw new InvalidArgumentException('Duplicate or namespaced XML field.');
                }
                foreach ($field->childNodes as $child) {
                    if (!\in_array($child->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], true)) {
                        throw new InvalidArgumentException('XML fields must contain plain text.');
                    }
                }
                $row[$field->tagName] = $field->textContent;
            }
            self::validateHeaders(array_keys($row));
            $rows[] = self::validateRow($row);
            self::checkCount($rows);
        }

        return $rows;
    }

    /**
     * @param list<string> $headers
     */
    private static function validateHeaders(array $headers): void
    {
        if ([] === $headers || \count($headers) > self::MAX_COLUMNS) {
            throw new InvalidArgumentException('Invalid import header.');
        }
        $seen = [];
        foreach ($headers as $header) {
            if ('' === $header || is_numeric($header) || \strlen($header) > 255 || !preg_match('//u', $header) || isset($seen[strtolower($header)])) {
                throw new InvalidArgumentException('Empty, invalid or duplicate import field.');
            }
            $seen[strtolower($header)] = true;
        }
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, string>
     */
    private static function validateRow(array $row): array
    {
        foreach ($row as $value) {
            if (!preg_match('//u', $value) || str_contains($value, "\0")) {
                throw new InvalidArgumentException('The import file contains invalid UTF-8 or binary data.');
            }
        }
        if (isset($row['ExpiryDate'], $row['ExpirationDate']) && $row['ExpiryDate'] !== $row['ExpirationDate']) {
            throw new InvalidArgumentException('Conflicting expiry date columns.');
        }
        if (isset($row['ExpirationDate'])) {
            $row['ExpiryDate'] = $row['ExpirationDate'];
        }

        return $row;
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private static function checkCount(array $rows): void
    {
        if (\count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('The import file contains more than 5000 users. Split the file into smaller batches.');
        }
    }
}
