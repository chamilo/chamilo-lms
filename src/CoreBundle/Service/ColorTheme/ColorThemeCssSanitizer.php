<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\ColorTheme;

use enshrined\svgSanitize\Sanitizer;
use InvalidArgumentException;
use Sabberworm\CSS\CSSList\AtRuleBlockList;
use Sabberworm\CSS\CSSList\CSSList;
use Sabberworm\CSS\CSSList\CSSListItem;
use Sabberworm\CSS\CSSList\KeyFrame;
use Sabberworm\CSS\OutputFormat;
use Sabberworm\CSS\Parser;
use Sabberworm\CSS\Parsing\SourceException;
use Sabberworm\CSS\Property\Charset;
use Sabberworm\CSS\Property\CSSNamespace;
use Sabberworm\CSS\Property\Import;
use Sabberworm\CSS\RuleSet\AtRuleSet;
use Sabberworm\CSS\RuleSet\DeclarationBlock;
use Sabberworm\CSS\RuleSet\DeclarationList;
use Sabberworm\CSS\Settings;
use Sabberworm\CSS\Value\CSSFunction;
use Sabberworm\CSS\Value\CSSString;
use Sabberworm\CSS\Value\URL;
use Sabberworm\CSS\Value\ValueList;
use Throwable;

/**
 * Turns custom.css into the CSS produced by a parser, then removes instructions
 * that can load remote content or read values out of the page.
 */
final class ColorThemeCssSanitizer
{
    private const array KEPT_BLOCK_AT_RULES = [
        'container',
        'layer',
        'media',
        'scope',
        'starting-style',
        'supports',
    ];

    private const array KEPT_SET_AT_RULES = [
        'counter-style',
        'font-face',
        'page',
        'property',
    ];

    public static function sanitize(string $css): string
    {
        if (str_contains($css, "\0")) {
            throw new InvalidArgumentException('The custom.css file is not valid CSS.');
        }

        $css = preg_replace("/^\xEF\xBB\xBF/", '', $css) ?? $css;
        if ('' === trim($css)) {
            return '';
        }

        try {
            $document = (new Parser($css, Settings::create()->withMultibyteSupport(true)->beStrict()))->parse();
        } catch (SourceException $strictFailure) {
            // A strict parse rejects escape tricks such as \75rl(…). Lenient parsing drops the
            // broken declaration. If nothing parseable remains, the file is rejected.
            try {
                $document = (new Parser($css, Settings::create()->withMultibyteSupport(true)))->parse();
            } catch (SourceException $exception) {
                throw new InvalidArgumentException('The custom.css file is not valid CSS.', 0, $exception);
            }
            if ([] === $document->getContents()) {
                throw new InvalidArgumentException('The custom.css file is not valid CSS.', 0, $strictFailure);
            }
        }

        self::sanitizeList($document);
        $rendered = $document->render(OutputFormat::create());
        self::assertRenderedCssIsSafe($rendered);

        return trim($rendered)."\n";
    }

    private static function sanitizeList(CSSList $list): void
    {
        foreach (array_values($list->getContents()) as $item) {
            if (!self::keepItem($item)) {
                $list->remove($item);
            }
        }
    }

    private static function keepItem(CSSListItem $item): bool
    {
        if ($item instanceof Import || $item instanceof CSSNamespace || $item instanceof Charset) {
            return false;
        }

        if ($item instanceof KeyFrame) {
            self::sanitizeList($item);

            return [] !== $item->getContents();
        }

        if ($item instanceof AtRuleBlockList) {
            if (!\in_array(strtolower($item->atRuleName()), self::KEPT_BLOCK_AT_RULES, true)) {
                return false;
            }
            self::sanitizeList($item);

            return [] !== $item->getContents();
        }

        if ($item instanceof AtRuleSet) {
            $name = strtolower($item->atRuleName());
            if (!\in_array($name, self::KEPT_SET_AT_RULES, true)) {
                return false;
            }
            if ('font-face' === $name && self::fontFaceUsesRemoteSource($item)) {
                return false;
            }

            return self::sanitizeRuleSet($item);
        }

        if ($item instanceof DeclarationBlock) {
            foreach (array_values($item->getSelectors()) as $selector) {
                if (self::selectorReadsAttributeValues($selector->getSelector())) {
                    $item->removeSelector($selector);
                }
            }
            if ([] === $item->getSelectors()) {
                return false;
            }

            return self::sanitizeRuleSet($item);
        }

        if ($item instanceof CSSList) {
            self::sanitizeList($item);

            return [] !== $item->getContents();
        }

        return false;
    }

    private static function sanitizeRuleSet(DeclarationList $ruleSet): bool
    {
        foreach ($ruleSet->getDeclarations() as $declaration) {
            $value = $declaration->getValue();
            if (self::propertyIsForbidden($declaration->getPropertyName()) || self::valueIsUnsafe($value)) {
                $ruleSet->removeDeclaration($declaration);

                continue;
            }
            self::repairColorFunctionSlash($value);
        }

        return [] !== $ruleSet->getDeclarations();
    }

    private static function fontFaceUsesRemoteSource(AtRuleSet $ruleSet): bool
    {
        foreach ($ruleSet->getDeclarations() as $declaration) {
            if ('src' === strtolower($declaration->getPropertyName()) && self::valueContainsUrl($declaration->getValue())) {
                return true;
            }
        }

        return false;
    }

    private static function propertyIsForbidden(string $property): bool
    {
        $property = strtolower($property);

        return 'behavior' === $property
            || str_ends_with($property, '-behavior')
            || str_ends_with($property, 'binding');
    }

    private static function selectorReadsAttributeValues(string $selector): bool
    {
        $decoded = self::decodeCssEscapes($selector);

        return 1 === preg_match('/\[[^\[\]]*=[^\[\]]*\]/', $decoded)
            || 1 === preg_match('/\[[^\[\]]*=[^\[\]]*\]/', $selector);
    }

    private static function valueIsUnsafe(mixed $value): bool
    {
        if ($value instanceof URL) {
            return null === self::acceptedUrl($value);
        }
        if ($value instanceof CSSFunction && 'expression' === strtolower($value->getName())) {
            return true;
        }
        if ($value instanceof CSSString) {
            return self::textIsUnsafe($value->getString());
        }
        if (\is_string($value)) {
            return self::textIsUnsafe($value);
        }
        if ($value instanceof ValueList) {
            foreach ($value->getListComponents() as $component) {
                if (self::valueIsUnsafe($component)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function valueContainsUrl(mixed $value): bool
    {
        if ($value instanceof URL) {
            return true;
        }
        if ($value instanceof ValueList) {
            foreach ($value->getListComponents() as $component) {
                if (self::valueContainsUrl($component)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The parser rewrites `rgb(var(--token) / 0.5)` as `rgb(var(--token), 0.5)`.
     * A variable that holds three channels only works with the slash form.
     */
    private static function repairColorFunctionSlash(mixed $value): void
    {
        if ($value instanceof CSSFunction) {
            $name = strtolower($value->getName());
            if (\in_array($name, ['rgb', 'rgba', 'hsl', 'hsla'], true)
                && ',' === $value->getListSeparator()
                && 2 === \count($value->getListComponents())
            ) {
                $parts = $value->getListComponents();
                if ($parts[0] instanceof CSSFunction && 'var' === strtolower($parts[0]->getName())) {
                    $value->setListSeparator('/');
                }
            }
        }
        if ($value instanceof ValueList) {
            foreach ($value->getListComponents() as $component) {
                self::repairColorFunctionSlash($component);
            }
        }
    }

    private static function acceptedUrl(URL $url): ?string
    {
        $raw = trim($url->getURL()->getString());
        // Whitespace is removed only to recognise the scheme. Data URIs keep their own spaces,
        // because SVG attributes are separated by them.
        $collapsed = preg_replace('/[\x00-\x20]+/', '', $raw) ?? $raw;
        if ('' === $collapsed || str_contains($raw, '\\')) {
            return null;
        }

        $lower = strtolower($collapsed);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'vbscript:') || str_starts_with($collapsed, '//')) {
            return null;
        }

        if (1 === preg_match('#^[a-z][a-z0-9+.-]*:#i', $collapsed)) {
            if (!str_starts_with($lower, 'data:image/')) {
                return null;
            }

            return self::acceptedDataImage($url, $raw);
        }

        if (str_starts_with($raw, '/') || str_starts_with($raw, '?') || str_contains($raw, '..')) {
            return null;
        }
        if (str_contains($raw, '?') || str_contains($raw, '#') || str_contains($raw, '\\') || preg_match('/\s/', $raw)) {
            return null;
        }

        $path = str_starts_with($raw, './') ? substr($raw, 2) : $raw;
        if (1 !== preg_match('#^(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+$#', $path)) {
            return null;
        }

        return $raw;
    }

    private static function acceptedDataImage(URL $url, string $compact): ?string
    {
        if (1 !== preg_match('#^data:image/(png|gif|jpe?g|webp|avif|bmp)(?:;charset=[A-Za-z0-9._-]+)?(?:;base64)?,.#i', $compact)) {
            if (1 !== preg_match('#^data:image/svg\+xml(?:;charset=[A-Za-z0-9._-]+)?(?:;base64)?,(.*)$#is', $compact, $matches)) {
                return null;
            }

            $svg = self::decodeDataPayload($compact, $matches[1]);
            if (null === $svg) {
                return null;
            }
            $clean = self::sanitizeSvg($svg);
            if (null === $clean) {
                return null;
            }
            if (self::svgWasReduced($svg, $clean)) {
                $url->getURL()->setString('data:image/svg+xml;base64,'.base64_encode($clean));
            }

            return $url->getURL()->getString();
        }

        return $url->getURL()->getString();
    }

    private static function decodeDataPayload(string $compact, string $payload): ?string
    {
        if (str_contains(strtolower($compact), ';base64,')) {
            $decoded = base64_decode($payload, true);

            return \is_string($decoded) && '' !== $decoded ? $decoded : null;
        }

        $decoded = rawurldecode($payload);

        return '' !== $decoded ? $decoded : null;
    }

    private static function sanitizeSvg(string $svg): ?string
    {
        if (!str_contains(strtolower($svg), '<svg')) {
            return null;
        }

        try {
            $clean = (new Sanitizer())->sanitize($svg);
        } catch (Throwable) {
            return null;
        }

        if (!\is_string($clean) || !str_contains(strtolower($clean), '<svg')) {
            return null;
        }

        return $clean;
    }

    private static function svgWasReduced(string $original, string $clean): bool
    {
        $withoutNamespace = preg_replace('#https?://www\.w3\.org/2000/svg#i', '', $original) ?? $original;
        $dangerous = '/<script|foreignObject|javascript:|vbscript:|\son[a-z]+\s*=|https?:|data:/i';
        if (1 === preg_match($dangerous, $withoutNamespace)) {
            return true;
        }

        return \strlen($clean) < (int) (\strlen($original) * 0.9);
    }

    private static function textIsUnsafe(string $text): bool
    {
        $decoded = strtolower(self::decodeCssEscapes($text));

        return str_contains($decoded, 'javascript:')
            || str_contains($decoded, 'vbscript:')
            || str_contains($decoded, 'expression(');
    }

    private static function assertRenderedCssIsSafe(string $css): void
    {
        $decoded = strtolower(self::decodeCssEscapes($css));
        foreach (['javascript:', 'vbscript:', '@import', '@namespace', 'expression(', '-moz-binding', 'behavior:'] as $needle) {
            if (str_contains($decoded, $needle)) {
                throw new InvalidArgumentException('The custom.css file contains instructions that cannot be kept.');
            }
        }
    }

    private static function decodeCssEscapes(string $value): string
    {
        $decoded = preg_replace_callback(
            '/\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(.))/s',
            static function (array $matches): string {
                if (isset($matches[1]) && '' !== $matches[1]) {
                    $code = hexdec($matches[1]);
                    if ($code < 1 || $code > 0x10FFFF) {
                        return "\u{FFFD}";
                    }

                    $character = mb_chr($code);

                    return \is_string($character) ? $character : "\u{FFFD}";
                }

                return $matches[2] ?? '';
            },
            $value
        );

        return \is_string($decoded) ? $decoded : $value;
    }
}
