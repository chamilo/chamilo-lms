<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use InvalidArgumentException;

use const SORT_NUMERIC;

final class ResourceSequenceGraph
{
    /**
     * Validate an explicit graph: edges point from prerequisite to dependent.
     * Keep isolated vertices only when explicitly included in the submitted graph.
     */
    public static function validate(mixed $nodes, mixed $edges, array $allowed): array
    {
        if (!\is_array($nodes) || !array_is_list($nodes) || !\is_array($edges) || !array_is_list($edges)
            || \count($nodes) > 500 || \count($edges) > 5000) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        $indegree = [];
        $outgoing = [];
        foreach ($nodes as $id) {
            if (!\is_int($id) || $id <= 0 || !isset($allowed[$id]) || isset($indegree[$id])) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $indegree[$id] = 0;
            $outgoing[$id] = [];
        }
        $normalized = [];
        foreach ($edges as $edge) {
            if (!\is_array($edge) || 2 !== \count($edge) || !array_is_list($edge)
                || !\is_int($edge[0]) || !\is_int($edge[1]) || $edge[0] === $edge[1]
                || !isset($indegree[$edge[0]], $indegree[$edge[1]]) || isset($outgoing[$edge[0]][$edge[1]])) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            [$from, $to] = $edge;
            $outgoing[$from][$to] = true;
            ++$indegree[$to];
            $normalized[] = [$from, $to];
        }
        $ready = array_keys(array_filter($indegree, static fn (int $degree): bool => 0 === $degree));
        $visited = 0;
        while ($ready) {
            $id = array_pop($ready);
            ++$visited;
            foreach (array_keys($outgoing[$id]) as $to) {
                if (0 === --$indegree[$to]) {
                    $ready[] = $to;
                }
            }
        }
        if ($visited !== \count($nodes)) {
            throw new InvalidArgumentException('A sequence cannot contain circular requirements.');
        }
        sort($nodes, SORT_NUMERIC);
        sort($normalized);

        return ['nodes' => $nodes, 'edges' => $normalized];
    }
}
