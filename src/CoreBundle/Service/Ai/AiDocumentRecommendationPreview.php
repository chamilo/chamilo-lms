<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\State\Wiki\WikiPageDiffService;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const LIBXML_NOERROR;
use const LIBXML_NONET;
use const LIBXML_NOWARNING;

final readonly class AiDocumentRecommendationPreview
{
    private const array BLOCKS = [
        'address', 'article', 'aside', 'blockquote', 'br', 'caption', 'dd', 'div', 'dl', 'dt',
        'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr',
        'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'td', 'th', 'tr', 'ul',
    ];

    public function __construct(
        private WikiPageDiffService $diff
    ) {}

    /**
     * @return array{original: list<array{type: string, text: string}>, proposed: list<array{type: string, text: string}>}
     */
    public function compare(string $original, string $proposed): array
    {
        // The wiki service accepts HTML. Escape the extracted text so literal tags and entities remain text.
        $segments = $this->diff->compareWords(
            htmlspecialchars($this->plainText($original), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($this->plainText($proposed), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );

        return [
            'original' => array_values(array_filter($segments, static fn (array $segment): bool => 'added' !== $segment['type'])),
            'proposed' => array_values(array_filter($segments, static fn (array $segment): bool => 'deleted' !== $segment['type'])),
        ];
    }

    private function plainText(string $html): string
    {
        $document = new DOMDocument();
        if (!$document->loadHTML('<meta charset="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }
        $body = $document->getElementsByTagName('body')->item(0);
        if (null === $body) {
            return '';
        }
        $parts = [];
        $this->collectText($body, $parts);
        $text = implode('', $parts);
        $lines = explode("\n", $text);
        $lines = array_map(static fn (string $line): string => trim(preg_replace('/[^\S\n]+/u', ' ', $line) ?? $line), $lines);

        return implode("\n", array_filter($lines, static fn (string $line): bool => '' !== $line));
    }

    /**
     * @param list<string> $parts
     */
    private function collectText(DOMNode $node, array &$parts): void
    {
        if ($node instanceof DOMText) {
            $parts[] = preg_replace('/\s+/u', ' ', $node->nodeValue ?? '') ?? '';

            return;
        }
        $tag = $node instanceof DOMElement ? strtolower($node->tagName) : '';
        if (\in_array($tag, ['head', 'script', 'style', 'template'], true)) {
            return;
        }
        $block = \in_array($tag, self::BLOCKS, true);
        if ($block) {
            $parts[] = "\n";
        }
        foreach ($node->childNodes as $child) {
            $this->collectText($child, $parts);
        }
        if ($block) {
            $parts[] = "\n";
        }
    }
}
