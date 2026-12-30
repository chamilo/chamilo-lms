<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Service\GlobalReporting\StudentCareerDiagramResults;
use PHPUnit\Framework\TestCase;
use stdClass;

final class StudentCareerDiagramResultsTest extends TestCase
{
    public function testImportedResultsRemainInOrderAndKeepTheirDisplayAttributes(): void
    {
        $diagram = ['nodes' => [['id' => '101'], ['id' => '102']]];
        $history = [101 => [1001 => ['Icon' => '0', 'Description' => 'First &amp; second', 'Period' => '2025-1', 'TeacherText' => 'Trainer', 'TeacherUsername' => 'Joe Anonymous', 'ScoreText' => 'Score', 'ScoreValue' => '0', 'Info' => 'Retry', 'IconColor' => 'red'], 2002 => ['Icon' => '1', 'TeacherUsername' => 'QA Trainer', 'ScoreValue' => '18', 'BgColor' => '#aabbcc', 'Color' => 'black', 'BorderColor' => 'green', 'IconColor' => 'green'], 3003 => ['Icon' => '2', 'Description' => 'Information', 'BgColor' => '#ffffff', 'Color' => 'black', 'BorderColor' => 'blue']], 999 => [100 => ['Icon' => '1', 'ScoreValue' => 'Unrelated']]];
        $result = StudentCareerDiagramResults::attach($diagram, serialize($history));
        self::assertFalse($result['resultsUnavailable']);
        $node = $result['nodes'][0];
        self::assertSame(['1001', '2002', '3003'], array_column($node['results'], 'id'));
        self::assertSame([0, 1, 2], array_column($node['results'], 'icon'));
        self::assertSame('First & second', $node['results'][0]['description']);
        self::assertSame('2025-1', $node['results'][0]['period']);
        self::assertSame('Trainer', $node['results'][0]['teacherText']);
        self::assertSame('', $node['results'][0]['teacher']);
        self::assertSame('0', $node['results'][0]['score']);
        self::assertSame('Retry', $node['results'][0]['info']);
        self::assertSame('red', $node['results'][0]['iconColor']);
        self::assertSame('Result Id = 2002', $node['results'][1]['description']);
        self::assertSame('QA Trainer', $node['results'][1]['teacher']);
        self::assertSame('18', $node['results'][1]['score']);
        self::assertSame('#ffffff', $node['backgroundColor']);
        self::assertSame('black', $node['textColor']);
        self::assertSame('blue', $node['borderColor']);
        self::assertSame([], $result['nodes'][1]['results']);
        self::assertSame(['nodes' => [['id' => '101'], ['id' => '102']]], $diagram);
    }

    public function testInvalidDataCannotIntroduceExecutableColoursOrObjects(): void
    {
        $diagram = ['nodes' => [['id' => '101']]];
        $result = StudentCareerDiagramResults::attach($diagram, serialize([101 => [1 => ['Icon' => '1', 'BgColor' => 'url(https://example.test)', 'IconColor' => 'red; color:blue', 'Description' => '<script>alert(1)</script>', 'Info' => ['invalid']]]]));
        self::assertArrayNotHasKey('backgroundColor', $result['nodes'][0]);
        self::assertNull($result['nodes'][0]['results'][0]['iconColor']);
        self::assertSame('alert(1)', $result['nodes'][0]['results'][0]['description']);
        self::assertSame('', $result['nodes'][0]['results'][0]['info']);
        self::assertTrue(StudentCareerDiagramResults::attach($diagram, 'invalid')['resultsUnavailable']);
        self::assertTrue(StudentCareerDiagramResults::attach($diagram, serialize(new stdClass()))['resultsUnavailable']);
        self::assertFalse(StudentCareerDiagramResults::attach($diagram, null)['resultsUnavailable']);
    }
}
