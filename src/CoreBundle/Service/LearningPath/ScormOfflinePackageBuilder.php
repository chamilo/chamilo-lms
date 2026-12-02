<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\LearningPath;

use DOMDocument;
use DOMElement;
use RuntimeException;
use Throwable;
use ZipArchive;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const LIBXML_NONET;

final class ScormOfflinePackageBuilder
{
    private const int MAX_ENTRIES = 20000;
    private const int MAX_SIZE = 2147483648;
    private const int MAX_MANIFEST_SIZE = 10485760;
    private const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    /**
     * Build a disposable copy; never modify or extract the stored package.
     *
     * @param resource $source
     *
     * @return array{path: string, entry: string}
     */
    public function build($source, ?string $organizationReference = null): array
    {
        $path = tempnam(sys_get_temp_dir(), 'chamilo_scorm_offline_');
        if (false === $path) {
            throw new RuntimeException('The offline package could not be prepared.');
        }

        try {
            $target = fopen($path, 'wb');
            if (false === $target) {
                throw new RuntimeException('The offline package could not be written.');
            }

            try {
                $size = stream_copy_to_stream($source, $target, self::MAX_SIZE + 1);
                if (false === $size || $size > self::MAX_SIZE) {
                    throw new RuntimeException('The SCORM package is too large or unreadable.');
                }
            } finally {
                fclose($target);
            }

            $archive = new ZipArchive();
            if (true !== $archive->open($path)) {
                throw new RuntimeException('The SCORM package could not be opened.');
            }

            try {
                [$files, $occupied, $manifestIndex, $manifestPath, $totalSize] = $this->inspect($archive);
                $xml = $archive->getFromIndex($manifestIndex, self::MAX_MANIFEST_SIZE + 1);
                if (false === $xml || \strlen($xml) > self::MAX_MANIFEST_SIZE) {
                    throw new RuntimeException('The SCORM manifest is too large or unreadable.');
                }

                $entry = $this->entryName($occupied);
                $html = $this->render($xml, $manifestPath, $files, $organizationReference);
                if ($archive->numFiles >= self::MAX_ENTRIES || $totalSize + \strlen($html) > self::MAX_SIZE) {
                    throw new RuntimeException('The offline package would exceed the SCORM archive limits.');
                }
                if (!$archive->addFromString($entry, $html)) {
                    throw new RuntimeException('The offline navigation page could not be added.');
                }
            } finally {
                if (!$archive->close()) {
                    throw new RuntimeException('The offline package could not be saved.');
                }
            }

            return ['path' => $path, 'entry' => $entry];
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        }
    }

    /**
     * @return array{array<string, true>, array<string, true>, int, string, int}
     */
    private function inspect(ZipArchive $archive): array
    {
        if ($archive->numFiles > self::MAX_ENTRIES) {
            throw new RuntimeException('The SCORM package contains too many files.');
        }

        $files = [];
        $occupied = [];
        $seen = [];
        $totalSize = 0;
        $manifestIndex = null;
        $manifestPath = '';
        $ambiguous = false;
        for ($i = 0; $i < $archive->numFiles; ++$i) {
            $stat = $archive->statIndex($i);
            if (false === $stat) {
                throw new RuntimeException('The SCORM package contains an unreadable entry.');
            }

            $raw = $stat['name'];
            if (preg_match('#^(?:\./)+$#', $raw)) {
                continue;
            }
            // Do not encourage extraction of archives containing traversal or symlinks.
            $name = $this->normalizePath($raw, '', false);
            if (null === $name || isset($seen[$name])) {
                throw new RuntimeException('The SCORM package contains an unsafe or duplicate path.');
            }
            $seen[$name] = true;
            $occupied[strtolower(explode('/', $name)[0])] = true;
            $operations = 0;
            $attributes = 0;
            if ($archive->getExternalAttributesIndex($i, $operations, $attributes) && 0120000 === (($attributes >> 16) & 0170000)) {
                throw new RuntimeException('The SCORM package contains a symbolic link.');
            }
            if (preg_match('/\.(?:php[0-9]*|phtml|phar)$/i', $name)) {
                throw new RuntimeException('The SCORM package contains a server-side executable.');
            }
            $totalSize += (int) $stat['size'];
            if ($totalSize > self::MAX_SIZE) {
                throw new RuntimeException('The uncompressed SCORM package is too large.');
            }
            if (str_ends_with($raw, '/')) {
                continue;
            }
            $files[$name] = true;
            if ('imsmanifest.xml' !== strtolower(basename($name))) {
                continue;
            }
            $depth = substr_count($name, '/');
            if (null === $manifestIndex || $depth < substr_count($manifestPath, '/')) {
                $manifestIndex = $i;
                $manifestPath = $name;
                $ambiguous = false;
            } elseif ($depth === substr_count($manifestPath, '/')) {
                $ambiguous = true;
            }
        }

        if (null === $manifestIndex || $ambiguous) {
            throw new RuntimeException('The SCORM package does not have an unambiguous manifest.');
        }

        return [$files, $occupied, $manifestIndex, $manifestPath, $totalSize];
    }

    /**
     * @param array<string, true> $occupied
     */
    private function entryName(array $occupied): string
    {
        if (!isset($occupied['index.html'])) {
            return 'index.html';
        }
        $name = 'chamilo-offline.html';
        for ($i = 2; isset($occupied[strtolower($name)]); ++$i) {
            $name = 'chamilo-offline-'.$i.'.html';
        }

        return $name;
    }

    /**
     * @param array<string, true> $files
     */
    private function render(string $xml, string $manifestPath, array $files, ?string $organizationReference): string
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $document->documentElement;
        if (!$loaded || null !== $document->doctype || !$root instanceof DOMElement || 'manifest' !== $root->localName) {
            throw new RuntimeException('The SCORM manifest is not valid or contains a document type.');
        }

        $organizations = $this->child($root, 'organizations');
        $resourceList = $this->child($root, 'resources');
        if (null === $organizations || null === $resourceList) {
            throw new RuntimeException('The SCORM manifest does not contain organizations and resources.');
        }
        $organization = null;
        $default = $organizations->getAttribute('default');
        $preferred = null;
        foreach ($organizations->childNodes as $node) {
            if (!$node instanceof DOMElement || 'organization' !== $node->localName) {
                continue;
            }
            $organization ??= $node;
            $identifier = $node->getAttribute('identifier');
            if ('' !== $default && $identifier === $default) {
                $organization = $node;
            }
            if (null !== $organizationReference && '' !== $organizationReference && $identifier === $organizationReference) {
                $preferred = $node;
            }
        }
        $organization = $preferred ?? $organization;
        if (null === $organization) {
            throw new RuntimeException('The SCORM manifest does not contain an organization.');
        }
        $resources = [];
        foreach ($resourceList->childNodes as $node) {
            if ($node instanceof DOMElement && 'resource' === $node->localName) {
                $id = $node->getAttribute('identifier');
                if ('' !== $id) {
                    $resources[$id] = $this->resourceUrl($node, $manifestPath, $files);
                }
            }
        }
        $first = null;
        $tree = $this->items($organization, $resources, $first);
        if (null === $first) {
            throw new RuntimeException('The SCORM package does not contain a visible local launch resource.');
        }
        $title = trim($this->child($organization, 'title')?->textContent ?? '') ?: 'Learning path';

        return $this->renderPage($title, $tree, $first);
    }

    private function renderPage(string $title, string $tree, string $first): string
    {
        $title = $this->escape($title);
        $initial = $this->escape($first);

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title} - Offline learning path</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; font: 1rem/1.5 system-ui, sans-serif; color: #172334; background: #fff; }
header { padding: 1rem 1.5rem; background: #17354d; color: #fff; }
h1 { margin: 0; font-size: 1.35rem; overflow-wrap: anywhere; }
header p { margin: .4rem 0 0; }
main { display: grid; grid-template-columns: minmax(15rem, 26%) 1fr; min-height: 80vh; }
nav { padding: 1rem; background: #f3f6f8; overflow-wrap: anywhere; }
nav h2 { font-size: 1.1rem; margin: 0 0 .75rem; }
nav ul { margin: .35rem 0; padding-inline-start: 1.2rem; }
nav li { margin: .45rem 0; }
a { color: #164e83; }
a:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
.unavailable { color: #535d68; }
iframe { display: block; width: 100%; height: 100%; min-height: 75vh; border: 0; }
@media (max-width: 700px) { main { grid-template-columns: 1fr; } nav { max-height: 40vh; overflow: auto; } }
</style>
</head>
<body>
<header><h1>{$title}</h1><p>Offline preview. Progress, grades and LMS services are not available. Scripts are disabled in this preview. Some content may require a compatible LMS or an internet connection.</p></header>
<main>
<nav aria-label="Table of contents"><h2>Contents</h2>{$tree}</nav>
<iframe name="lesson-content" title="Learning path content" sandbox="allow-same-origin" src="{$initial}"></iframe>
</main>
</body>
</html>
HTML;
    }

    private function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $name === $child->localName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @param array<string, string|null> $resources
     */
    private function items(DOMElement $parent, array $resources, ?string &$first): string
    {
        $html = '';
        foreach ($parent->childNodes as $item) {
            if (!$item instanceof DOMElement || 'item' !== $item->localName) {
                continue;
            }
            if (\in_array(strtolower(trim($item->getAttribute('isvisible'))), ['false', '0'], true)) {
                continue;
            }
            $title = $this->escape(trim($this->child($item, 'title')?->textContent ?? '') ?: 'Untitled');
            $reference = $item->getAttribute('identifierref');
            $url = $resources[$reference] ?? null;
            if (null !== $url) {
                $url = $this->withParameters($url, $item->getAttribute('parameters'));
                $first ??= $url;
                $label = '<a href="'.$this->escape($url).'" target="lesson-content">'.$title.'</a>';
            } elseif ('' !== $reference) {
                $label = '<span class="unavailable">'.$title.' (not available offline)</span>';
            } else {
                $label = '<span>'.$title.'</span>';
            }
            $html .= '<li>'.$label.$this->items($item, $resources, $first).'</li>';
            if (\strlen($html) > self::MAX_MANIFEST_SIZE) {
                throw new RuntimeException('The offline navigation page is too large.');
            }
        }

        return '' === $html ? '' : '<ul>'.$html.'</ul>';
    }

    /**
     * Resolve a resource within the ZIP only; never fetch external content.
     *
     * @param array<string, true> $files
     */
    private function resourceUrl(DOMElement $resource, string $manifestPath, array $files): ?string
    {
        $href = trim($resource->getAttribute('href'));
        if ('' === $href) {
            return null;
        }
        $base = '.' === \dirname($manifestPath) ? '' : \dirname($manifestPath).'/';
        $bases = [];
        for ($node = $resource; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttributeNS(self::XML_NAMESPACE, 'base')) {
                array_unshift($bases, $node->getAttributeNS(self::XML_NAMESPACE, 'base'));
            }
        }
        foreach ($bases as $part) {
            if ('' === $part) {
                continue;
            }
            if (strpbrk($part, '?#')) {
                return null;
            }
            $resolved = $this->normalizePath($part, $base, true, true);
            if (null === $resolved) {
                return null;
            }
            $decoded = rawurldecode($part);
            $isDirectory = str_ends_with($decoded, '/') || \in_array(basename($decoded), ['.', '..'], true);
            $directory = $isDirectory ? $resolved : \dirname($resolved);
            $base = \in_array($directory, ['', '.'], true) ? '' : $directory.'/';
        }
        $parts = preg_split('/(?=[?#])/', $href, 2);
        if (false === $parts) {
            return null;
        }
        $path = $this->normalizePath($parts[0], $base, true);
        if (null === $path || !isset($files[$path]) || preg_match('/[\x00-\x1f\x7f]/', $href)) {
            return null;
        }

        return implode('/', array_map('rawurlencode', explode('/', $path))).($parts[1] ?? '');
    }

    private function normalizePath(string $path, string $base, bool $url, bool $allowRoot = false): ?string
    {
        if ($url) {
            $path = rawurldecode($path);
        }
        if ('' === $path || str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f:]/', $path)) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $base.$path) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }
            if ('..' === $segment) {
                if (!$url || [] === $segments) {
                    return null;
                }
                array_pop($segments);
            } else {
                // These names are ambiguous when extracting on Windows.
                if (rtrim($segment, ' .') !== $segment) {
                    return null;
                }
                $segments[] = $segment;
            }
        }

        return [] === $segments && !$allowRoot ? null : implode('/', $segments);
    }

    private function withParameters(string $url, string $parameters): string
    {
        $parameters = trim($parameters);
        if ('' === $parameters || preg_match('/[\x00-\x1f\x7f#]/', $parameters)) {
            return $url;
        }
        $parts = explode('#', $url, 2);
        $parts[0] .= (str_contains($parts[0], '?') ? '&' : '?').ltrim($parameters, '?&');

        return implode('#', $parts);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
