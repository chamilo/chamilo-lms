<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * Escapes stored (raw) values on output, for the XML files the legacy exports write by hand.
 */
final class XmlEscaper
{
    /**
     * Text of an element or attribute: markup characters and quotes become entities, characters XML 1.0 forbids
     * are dropped. SimpleXML (session_import.php) decodes the entities back, so the file round-trips.
     */
    public static function text(mixed $value): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * An element name built from data (a column header, an extra field variable): anything that is not valid in
     * a name becomes "_", so it can never close the element or add attributes.
     */
    public static function tagName(int|string $name): string
    {
        $tag = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $name) ?? '';
        if ('' === $tag || 1 !== preg_match('/^[A-Za-z_]/', $tag)) {
            $tag = '_'.$tag;
        }

        return $tag;
    }
}
