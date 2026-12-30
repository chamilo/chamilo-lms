<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\Slack;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * Builds Block Kit messages. Chamilo content is untrusted: it is reduced to plain text and every
 * piece that goes into a mrkdwn field is escaped, so it cannot inject links, mentions or formatting.
 */
class SlackMessageBuilder
{
    private const EXCERPT_LENGTH = 300;

    /**
     * @return array{text: string, blocks: array<int, array<string, mixed>>}
     */
    public static function build(string $heading, string $title, string $url, string $linkLabel, string $body = '', string $context = ''): array
    {
        $heading = self::decode($heading);
        $title = self::decode($title);
        // Slack rejects buttons with relative URLs: without an absolute one, send the text only.
        $hasLink = 1 === preg_match('#^https?://#i', $url);

        $blocks = [
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => '*'.self::escape($heading).'*'."\n".($hasLink
                        ? '<'.self::escapeUrl($url).'|'.self::escapeLinkLabel($title).'>'
                        : self::escape($title)),
                ],
            ],
        ];

        $body = self::excerpt($body);
        if ('' !== $body) {
            $blocks[] = [
                'type' => 'section',
                'text' => ['type' => 'plain_text', 'text' => $body, 'emoji' => false],
            ];
        }

        $context = self::decode($context);
        if ('' !== $context) {
            $blocks[] = [
                'type' => 'context',
                'elements' => [['type' => 'plain_text', 'text' => $context, 'emoji' => false]],
            ];
        }

        if ($hasLink) {
            $blocks[] = [
                'type' => 'actions',
                'elements' => [[
                    'type' => 'button',
                    'text' => ['type' => 'plain_text', 'text' => self::decode($linkLabel)],
                    'url' => $url,
                ]],
            ];
        }

        return [
            // Fallback for notifications and clients that cannot show blocks.
            'text' => self::escape($heading.': '.$title),
            'blocks' => $blocks,
        ];
    }

    public static function toPlainText(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Titles and labels are plain text that may carry HTML entities: decode them, keep everything else.
     */
    public static function decode(string $text): string
    {
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    private static function escapeLinkLabel(string $text): string
    {
        return str_replace('|', '¦', self::escape($text));
    }

    private static function escapeUrl(string $url): string
    {
        // Slack treats & as the start of an entity inside <url|label>, the same as < and >.
        return str_replace(['&', '<', '>', '|', ' '], ['&amp;', '%3C', '%3E', '%7C', '%20'], $url);
    }

    private static function excerpt(string $html): string
    {
        $text = self::toPlainText($html);
        if (mb_strlen($text) <= self::EXCERPT_LENGTH) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::EXCERPT_LENGTH - 1)).'…';
    }
}
