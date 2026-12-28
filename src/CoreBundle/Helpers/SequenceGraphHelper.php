<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Fhaculty\Graph\Graph;
use Graphp\GraphViz\GraphViz;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * The picture of a course or session sequence.
 */
final readonly class SequenceGraphHelper
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * The graph as a "data:" image, or null when it cannot be drawn: Graphviz is an optional program,
     * and the list of requirements is shown without it.
     */
    public function renderImage(Graph $graph): ?string
    {
        $graph->setAttribute('graphviz.node.fontname', 'arial');

        try {
            return (new GraphViz())->createImageSrc($graph);
        } catch (UnexpectedValueException $exception) {
            $this->logger->warning('The sequence graph could not be drawn. Is Graphviz installed?', [
                'exception' => $exception,
            ]);

            return null;
        }
    }
}
