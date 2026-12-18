<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\CareerDiagramData;
use Fhaculty\Graph\Graph;
use PHPUnit\Framework\TestCase;

final class CareerDiagramDataTest extends TestCase
{
    public function testImportedGraphAndLinksAreReadAsData(): void
    {
        $graph = new Graph();
        foreach ([101, 102, 103] as $index => $id) {
            $vertex = $graph->createVertex($id);
            $vertex->setGroup($index + 1);
            foreach ([
                'graphviz.label' => '<b>QA '.$id.'</b>', 'DefinedColor' => '#abc',
                'Notes' => 'Notes '.$id, 'Row' => '1', 'Column' => (string) ($index + 1),
                'Group' => '1:Year 1', 'SubGroup' => 103 === $id ? '2:Optional' : '1:Required',
                'DrawArrowFrom' => 102 === $id ? '101' : '',
                'Connections' => 103 === $id ? 'SG1-SG2' : '',
                'LinkedElement' => 101 === $id ? 'https://example.org/path' : 'javascript:alert(1)',
            ] as $name => $value) {
                $vertex->setAttribute($name, $value);
            }
        }
        $serialized = serialize($graph);
        $data = CareerDiagramData::read($serialized, 'Guide@https://example.org/guide,Unsafe@javascript:alert(1),Plain label');
        self::assertFalse($data['unavailable']);
        self::assertCount(3, $data['nodes']);
        self::assertCount(3, $data['groups']);
        self::assertCount(2, $data['edges']);
        self::assertSame('QA 101', $data['nodes'][0]['title']);
        self::assertSame('https://example.org/path', $data['nodes'][0]['url']);
        self::assertNull($data['nodes'][1]['url']);
        self::assertContains(['from' => 'v:101', 'to' => 'v:102'], $data['edges']);
        self::assertContains(['from' => 'sg:1', 'to' => 'sg:2'], $data['edges']);
        self::assertSame(['label' => 'Unsafe', 'url' => null], $data['links'][1]);
        self::assertSame($serialized, serialize($graph));
        self::assertTrue(CareerDiagramData::read('not a graph', null)['unavailable']);
        self::assertFalse(CareerDiagramData::read(null, null)['unavailable']);
    }

    public function testCoursesSharingAnImportedCellRemainVisible(): void
    {
        $graph = new Graph();
        foreach ([101, 102, 103] as $id) {
            $vertex = $graph->createVertex($id);
            $vertex->setGroup(1);
            foreach ([
                'graphviz.label' => 'Course '.$id, 'DefinedColor' => '', 'Notes' => '',
                'Row' => 103 === $id ? '2' : '1', 'Column' => '1',
                'Group' => '1:Year 1', 'SubGroup' => '1:Required',
                'Connections' => '', 'DrawArrowFrom' => 102 === $id ? '101' : '', 'LinkedElement' => '',
            ] as $name => $value) {
                $vertex->setAttribute($name, $value);
            }
        }
        $serialized = serialize($graph);
        $data = CareerDiagramData::read($serialized, null);
        self::assertFalse($data['unavailable']);
        self::assertSame(['101', '102', '103'], array_column($data['nodes'], 'id'));
        self::assertSame([1, 1, 2], array_column($data['nodes'], 'row'));
        self::assertSame([1, 1, 1], array_column($data['nodes'], 'column'));
        self::assertSame(['v:101', 'v:102', 'v:103'], $data['groups'][0]['members']);
        self::assertContains(['from' => 'v:101', 'to' => 'v:102'], $data['edges']);
        self::assertSame($serialized, serialize($graph));
    }

    public function testUnsafeLinkListCannotBeSaved(): void
    {
        self::assertTrue(CareerDiagramData::validLinkList('Documentation@https://example.org/guide,Local@/admin/careers,Plain label'));
        foreach (['Guide@javascript:alert(1)', 'Guide@//example.org', 'Guide@/\example.org', 'Guide@data:text/html,x', '&lt;img src=x onerror=x&gt;', 'Guide@https://example.org/"', 'Guide@javascript&colon;alert(1)', 'Guide&commat;javascript&colon;alert(1)'] as $value) {
            self::assertFalse(CareerDiagramData::validLinkList($value), $value);
        }
    }
}
