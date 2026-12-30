<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\ExerciseHotspotGeometryHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A hotspot answer is scored by whether the learner's click lands inside the teacher's shape, and a delineation
 * answer by how much two polygons overlap. A wrong boundary rule silently awards or denies marks, so the edges of
 * every shape are pinned here.
 */
final class ExerciseHotspotGeometryHelperTest extends TestCase
{
    private ExerciseHotspotGeometryHelper $helper;

    protected function setUp(): void
    {
        $this->helper = new ExerciseHotspotGeometryHelper();
    }

    #[DataProvider('pointProvider')]
    public function testIsPointInHotspot(float $x, float $y, string $type, string $coordinates, bool $expected): void
    {
        $this->assertSame($expected, $this->helper->isPointInHotspot(['x' => $x, 'y' => $y], $type, $coordinates));
    }

    /**
     * @return iterable<string, array{float, float, string, string, bool}>
     */
    public static function pointProvider(): iterable
    {
        // Box shapes are "x;y|width|height".
        yield 'square: inside' => [15, 15, 'square', '10;10|20|20', true];

        yield 'square: on the border counts' => [10, 30, 'square', '10;10|20|20', true];

        yield 'square: just outside' => [30.01, 15, 'square', '10;10|20|20', false];

        yield 'circle: centre' => [20, 20, 'circle', '10;10|20|20', true];

        yield 'circle: bounding-box corner is outside the ellipse' => [10, 10, 'circle', '10;10|20|20', false];

        yield 'circle: on the right edge' => [30, 20, 'circle', '10;10|20|20', true];

        yield 'circle: zero width is never a hit' => [10, 10, 'circle', '10;10|0|20', false];

        yield 'poly: inside a triangle' => [5, 3, 'poly', '0;0|10;0|5;10', true];

        yield 'poly: outside a triangle' => [1, 9, 'poly', '0;0|10;0|5;10', false];

        yield 'poly: fewer than three vertices' => [1, 1, 'poly', '0;0|10;0', false];

        yield 'unknown type never matches' => [1, 1, 'star', '0;0|10|10', false];

        yield 'square: garbage coordinates' => [1, 1, 'square', 'abc', false];
    }

    public function testConcavePolygonExcludesItsNotch(): void
    {
        // A "U" shape: the notch between the arms must not count as inside.
        $u = '0;0|9;0|9;9|6;9|6;3|3;3|3;9|0;9';

        $this->assertTrue($this->helper->isPointInPolygon(['x' => 1, 'y' => 6], $u));
        $this->assertFalse($this->helper->isPointInPolygon(['x' => 4.5, 'y' => 6], $u));
        $this->assertTrue($this->helper->isPointInPolygon(['x' => 4.5, 'y' => 1], $u));
    }

    public function testDecodeHotspotPointReadsAnswerIdPrefix(): void
    {
        $this->assertSame(['x' => 12.5, 'y' => 3.0, 'answerId' => 7], $this->helper->decodeHotspotPoint(' 7:12.5;3 '));
        $this->assertSame(['x' => 1.0, 'y' => 2.0], $this->helper->decodeHotspotPoint('1;2'));
        // An answer id of 0 is "no answer id", not a key with value 0.
        $this->assertSame(['x' => 1.0, 'y' => 2.0], $this->helper->decodeHotspotPoint('0:1;2'));
    }

    public function testDecodeHotspotPointRejectsMalformedInput(): void
    {
        $this->assertNull($this->helper->decodeHotspotPoint(''));
        $this->assertNull($this->helper->decodeHotspotPoint('5'));
        $this->assertNull($this->helper->decodeHotspotPoint('a;b'));
    }

    public function testParseBoxCoordinatesDefaultsMissingSizeToZero(): void
    {
        $this->assertSame([['x' => 4.0, 'y' => 5.0], 6.0, 7.0], $this->helper->parseBoxCoordinates('4;5|6|7'));
        $this->assertSame([['x' => 4.0, 'y' => 5.0], 0.0, 0.0], $this->helper->parseBoxCoordinates('4;5'));
        $this->assertSame([null, 0.0, 0.0], $this->helper->parseBoxCoordinates(''));
    }

    public function testDelineationPolygonAcceptsSlashSeparatorAndDropsClosingPoint(): void
    {
        $polygon = $this->helper->parseDelineationPolygon('0;0/10;0/10;10/0;10/0;0');

        $this->assertCount(4, $polygon);
        $this->assertSame(['x' => 0.0, 'y' => 10.0], $polygon[3]);
    }

    public function testClosingPointIsKeptWhenItWouldLeaveLessThanThreeVertices(): void
    {
        $three = [['x' => 0.0, 'y' => 0.0], ['x' => 5.0, 'y' => 5.0], ['x' => 0.0, 'y' => 0.0]];

        $this->assertSame($three, $this->helper->removeDuplicateClosingPoint($three));
    }

    public function testEncodePolygonRoundTripsThroughParse(): void
    {
        $polygon = [['x' => 1.5, 'y' => 2.0], ['x' => 3.0, 'y' => 4.0], ['x' => 5.0, 'y' => 1.0]];

        $this->assertSame($polygon, $this->helper->parseDelineationPolygon($this->helper->encodePolygonCoordinates($polygon)));
    }

    public function testUnionBounds(): void
    {
        $this->assertNull($this->helper->getPolygonUnionBounds([], []));
        $this->assertSame(
            ['minX' => 0.0, 'maxX' => 20.0, 'minY' => -5.0, 'maxY' => 10.0],
            $this->helper->getPolygonUnionBounds(
                [['x' => 0.0, 'y' => 0.0], ['x' => 10.0, 'y' => 10.0]],
                [['x' => 20.0, 'y' => -5.0]],
            )
        );
    }

    public function testIdenticalPolygonsOverlapFully(): void
    {
        $square = $this->square(0, 0, 100);

        $metrics = $this->helper->getDelineationOverlapMetrics($square, $square);

        $this->assertSame(100.0, $metrics['overlap']);
        $this->assertSame(0.0, $metrics['missing']);
        $this->assertSame(0.0, $metrics['excess']);
    }

    public function testDisjointPolygonsDoNotOverlap(): void
    {
        $expected = $this->square(0, 0, 50);
        $student = $this->square(200, 200, 50);

        $metrics = $this->helper->getDelineationOverlapMetrics($expected, $student);

        $this->assertSame(0.0, $metrics['overlap']);
        $this->assertSame(100.0, $metrics['missing']);
        $this->assertFalse($this->helper->polygonsOverlap($expected, $student));
    }

    public function testHalfCoveredPolygonReportsHalfMissing(): void
    {
        // The learner drew the left half of the expected square: nothing excess, half missing.
        $metrics = $this->helper->getDelineationOverlapMetrics($this->square(0, 0, 100), [
            ['x' => 0.0, 'y' => 0.0], ['x' => 50.0, 'y' => 0.0], ['x' => 50.0, 'y' => 100.0], ['x' => 0.0, 'y' => 100.0],
        ]);

        $this->assertEqualsWithDelta(50.0, $metrics['overlap'], 3.0);
        $this->assertEqualsWithDelta(50.0, $metrics['missing'], 3.0);
        $this->assertSame(0.0, $metrics['excess']);
    }

    public function testOversizedAnswerReportsExcessRelativeToExpectedArea(): void
    {
        // A learner square twice as wide covers all of the expected one and as much again outside it.
        $metrics = $this->helper->getDelineationOverlapMetrics($this->square(0, 0, 100), [
            ['x' => 0.0, 'y' => 0.0], ['x' => 200.0, 'y' => 0.0], ['x' => 200.0, 'y' => 100.0], ['x' => 0.0, 'y' => 100.0],
        ]);

        $this->assertEqualsWithDelta(100.0, $metrics['overlap'], 3.0);
        $this->assertEqualsWithDelta(100.0, $metrics['excess'], 4.0);
    }

    public function testEmptyInputsAreTotalMiss(): void
    {
        $this->assertSame(
            ['overlap' => 0.0, 'missing' => 100.0, 'excess' => 100.0],
            $this->helper->getDelineationOverlapMetrics([], [])
        );
        // No expected area: nothing can be matched, whatever the learner drew.
        $this->assertSame(
            ['overlap' => 0.0, 'missing' => 100.0, 'excess' => 100.0],
            $this->helper->getDelineationOverlapMetrics([], $this->square(0, 0, 10))
        );
    }

    /**
     * @return array<int, array{x: float, y: float}>
     */
    private function square(float $x, float $y, float $side): array
    {
        return [
            ['x' => $x, 'y' => $y],
            ['x' => $x + $side, 'y' => $y],
            ['x' => $x + $side, 'y' => $y + $side],
            ['x' => $x, 'y' => $y + $side],
        ];
    }
}
