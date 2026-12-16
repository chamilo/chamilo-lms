<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\ResourceSequenceGraph;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResourceSequenceGraphTest extends TestCase
{
    public function testRequirementsRetainExactResourceIds(): void
    {
        $allowed = array_fill_keys([12, 112, 212, 9], true);
        $result = ResourceSequenceGraph::validate([212, 12, 112, 9], [[112, 212], [12, 212]], $allowed);
        self::assertSame([9, 12, 112, 212], $result['nodes']);
        self::assertSame([[12, 212], [112, 212]], $result['edges']);
        self::assertSame(['nodes' => [], 'edges' => []], ResourceSequenceGraph::validate([], [], $allowed));
    }

    #[DataProvider('invalidGraphs')]
    public function testRejectsInvalidGraphs(mixed $nodes, mixed $edges): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceSequenceGraph::validate($nodes, $edges, [1 => true, 2 => true, 3 => true]);
    }

    public static function invalidGraphs(): iterable
    {
        yield 'self reference' => [[1], [[1, 1]]];

        yield 'direct cycle' => [[1, 2], [[1, 2], [2, 1]]];

        yield 'indirect cycle' => [[1, 2, 3], [[1, 2], [2, 3], [3, 1]]];

        yield 'duplicate edge' => [[1, 2], [[1, 2], [1, 2]]];

        yield 'duplicate node' => [[1, 1], []];

        yield 'foreign node' => [[1, 4], [[1, 4]]];

        yield 'missing node' => [[1], [[1, 2]]];

        yield 'numeric string' => [[1, '2'], [[1, 2]]];

        yield 'invalid edge shape' => [[1, 2], [['from' => 1, 'to' => 2]]];

        yield 'invalid collection' => [null, []];
    }
}
