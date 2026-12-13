<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use RuntimeException;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

final class CourseExportFile
{
    private const array XML_COLUMNS = ['code', 'title', 'category_code', 'category_name', 'tutor_name', 'course_language', 'students', 'teachers'];

    /**
     * Keep the legacy item and field names, with a single root for a well-formed XML document.
     *
     * @param resource               $stream
     * @param iterable<list<string>> $rows
     */
    public static function writeXml($stream, iterable $rows): void
    {
        self::write($stream, '<?xml version="1.0" encoding="UTF-8"?>'."\n<courses>\n");
        foreach ($rows as $row) {
            self::write($stream, "  <item>\n");
            foreach (self::XML_COLUMNS as $index => $column) {
                $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $row[$index]) ?? '';
                self::write($stream, '    <'.$column.'>'.htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8').'</'.$column.">\n");
            }
            self::write($stream, "  </item>\n");
        }
        self::write($stream, "</courses>\n");
    }

    /**
     * @param resource $stream
     */
    private static function write($stream, string $value): void
    {
        if (\strlen($value) !== fwrite($stream, $value)) {
            throw new RuntimeException('Unable to write course XML export.');
        }
    }
}
