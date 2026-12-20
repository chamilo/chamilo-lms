<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\AiProvider;

/**
 * Removes transport formatting from HTML chapter responses, not from authored documents.
 */
final class LearningPathChapterHtml
{
    public static function normalize(string $content): string
    {
        // The model may return a Markdown code block even when asked for raw HTML.
        if (preg_match('/\A\s*(`{3,}|~{3,})[ \t]*(?:html)?[ \t]*\R(?=\s*<)/i', $content, $matches)) {
            $content = substr($content, \strlen($matches[0]));
            $fence = preg_quote($matches[1][0], '/').'{'.\strlen($matches[1]).',}';

            return preg_replace('/\R[ \t]*'.$fence.'[ \t]*\s*\z/', '', $content) ?? $content;
        }

        // Some responses leave only the language identifier on the first line.
        // Do not remove HTML from prose, markup or code examples within the chapter.
        if (preg_match('/\A\s*html[ \t]*\R(?=\s*<(?:!doctype\b|[a-z]))/i', $content, $matches)) {
            $content = substr($content, \strlen($matches[0]));

            return preg_replace('/\R[ \t]*(?:`{3,}|~{3,})[ \t]*\s*\z/', '', $content) ?? $content;
        }

        return $content;
    }
}
