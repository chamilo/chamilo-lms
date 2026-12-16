<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Fhaculty\Graph\Graph;
use InvalidArgumentException;
use Throwable;
use UnserializeApi;

use const ENT_HTML5;
use const ENT_QUOTES;

/** Read the existing CSV-imported graph, without generating executable HTML or JavaScript. */
final class CareerDiagramData
{
    public static function read(?string $serialized, ?string $links): array
    {
        $result = ['nodes' => [], 'groups' => [], 'edges' => [], 'links' => self::links($links ?? ''), 'unavailable' => false];
        if (null === $serialized || '' === $serialized) {
            return $result;
        }

        try {
            if (\strlen($serialized) > 5000000) {
                throw new InvalidArgumentException('Diagram exceeds the supported size.');
            }
            $graph = UnserializeApi::unserialize('career', $serialized, true);
            if (!$graph instanceof Graph) {
                throw new InvalidArgumentException('Invalid career diagram.');
            }
            $nodes = [];
            $groups = [];
            $edges = [];
            foreach ($graph->getVertices() as $vertex) {
                $id = (string) $vertex->getId();
                $key = 'v:'.$id;
                $row = self::position($vertex->getAttribute('Row'));
                $column = self::position($vertex->getAttribute('Column'));
                if (\count($nodes) >= 500 || '' === $id || \strlen($id) > 128 || isset($nodes[$key])) {
                    throw new InvalidArgumentException('Unsupported career diagram layout.');
                }
                $color = trim((string) $vertex->getAttribute('DefinedColor'));
                $nodes[$key] = [
                    'key' => $key, 'id' => $id, 'row' => $row, 'column' => $column,
                    'title' => self::text((string) $vertex->getAttribute('graphviz.label')),
                    'notes' => self::text((string) $vertex->getAttribute('Notes')),
                    'url' => self::safeLink((string) $vertex->getAttribute('LinkedElement')),
                    'color' => preg_match('/^(?:#[0-9a-f]{3}(?:[0-9a-f]{3})?|[a-z]{1,20})$/iD', $color) ? $color : null,
                ];
                foreach (['Group' => 'g:', 'SubGroup' => 'sg:'] as $attribute => $prefix) {
                    [$groupId, $label] = array_pad(explode(':', (string) $vertex->getAttribute($attribute), 2), 2, '');
                    if ('' === $groupId || '0' === $groupId) {
                        continue;
                    }
                    $groupKey = $prefix.$groupId;
                    $groups[$groupKey] ??= ['key' => $groupKey, 'label' => self::text($label), 'subgroup' => 'sg:' === $prefix, 'members' => []];
                    $groups[$groupKey]['members'][] = $key;
                }
                // The administrative legacy renderer uses these two CSV attributes,
                // not the DependedOn edges stored separately by the importer.
                $connections = trim((string) $vertex->getAttribute('Connections'));
                if ('' !== $connections) {
                    $edges[] = self::connection($connections);
                }
                $arrow = trim((string) $vertex->getAttribute('DrawArrowFrom'));
                if ('' !== $arrow) {
                    $edges[] = str_contains($arrow, '-') ? self::connection($arrow) : ['from' => self::reference($arrow), 'to' => $key];
                }
            }
            $known = $nodes + $groups;
            $unique = [];
            foreach ($edges as $edge) {
                if (!isset($known[$edge['from']], $known[$edge['to']])) {
                    throw new InvalidArgumentException('Unknown diagram connection.');
                }
                $unique[serialize($edge)] = $edge;
            }
            $result['nodes'] = array_values($nodes);
            $result['groups'] = array_values($groups);
            $result['edges'] = array_values($unique);
        } catch (Throwable) {
            // Keep the original stored graph intact; the caller can inspect the legacy view.
            $result['unavailable'] = true;
        }

        return $result;
    }

    public static function validLinkList(string $value): bool
    {
        if (\strlen($value) > 16000 || preg_match('/[<>\x00-\x1f\x7f]/', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            return false;
        }
        // Match the shared form sanitizer's entity decoding before splitting the legacy format.
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach (explode(',', $value) as $entry) {
            if (str_contains($entry, '@')) {
                [$label, $url] = explode('@', $entry, 2);
                if ('' === trim($label) || str_contains($url, '@') || null === self::safeLink($url)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function links(string $value): array
    {
        $links = [];
        foreach (\array_slice(explode(',', $value), 0, 200) as $entry) {
            [$label, $url] = array_pad(explode('@', $entry, 2), 2, '');
            if ('' !== trim($label)) {
                $links[] = ['label' => self::text($label), 'url' => self::safeLink($url)];
            }
        }

        return $links;
    }

    private static function safeLink(string $value): ?string
    {
        $url = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ('' === $url || \strlen($url) > 4000 || preg_match('/[\x00-\x20\x7f<>"\'\\\]/', $url)) {
            return null;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }
        $parts = parse_url($url);
        if (false === $parts || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    private static function text(string $value): string
    {
        return mb_substr(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 16000);
    }

    private static function position(mixed $value): int
    {
        if ((!\is_int($value) && !\is_string($value)) || !ctype_digit((string) $value) || (int) $value < 1 || (int) $value > 100) {
            throw new InvalidArgumentException('Invalid diagram coordinate.');
        }

        return (int) $value;
    }

    private static function reference(string $value): string
    {
        return match (true) {
            str_starts_with($value, 'SG') => 'sg:'.substr($value, 2),
            str_starts_with($value, 'G') => 'g:'.substr($value, 1),
            default => 'v:'.$value,
        };
    }

    private static function connection(string $value): array
    {
        $parts = explode('-', $value);
        if (2 !== \count($parts) || '' === $parts[0] || '' === $parts[1]) {
            throw new InvalidArgumentException('Invalid diagram connection.');
        }

        return ['from' => self::reference(trim($parts[0])), 'to' => self::reference(trim($parts[1]))];
    }
}
