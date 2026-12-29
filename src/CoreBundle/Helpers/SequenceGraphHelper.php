<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Fhaculty\Graph\Graph;

/**
 * The nodes and links of a course or session sequence, which the browser draws.
 */
final class SequenceGraphHelper
{
    /**
     * @return array{nodes: list<array{id: int, label: string}>, edges: list<array{int, int}>}
     */
    public function toDiagram(Graph $graph): array
    {
        $nodes = [];
        foreach ($graph->getVertices() as $vertex) {
            $id = (int) $vertex->getId();
            // The stored graphs keep the title in this attribute.
            $nodes[] = ['id' => $id, 'label' => (string) $vertex->getAttribute('graphviz.label', (string) $id)];
        }

        $edges = [];
        foreach ($graph->getEdges() as $edge) {
            $edges[] = [(int) $edge->getVertexStart()->getId(), (int) $edge->getVertexEnd()->getId()];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
