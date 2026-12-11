<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\DelineationThresholds;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pass thresholds of a delineation question decide whether a learner's polygon is "Acceptable". They are only
 * "set" when the teacher gave all three, and saving them must never destroy the success/failure scenario that shares
 * the same stored JSON.
 */
final class DelineationThresholdsTest extends TestCase
{
    public function testAllThreeValidValuesAreSet(): void
    {
        $t = DelineationThresholds::fromValues('60', 20, '30 %');

        $this->assertNotNull($t);
        $this->assertSame([60, 20, 30], [$t->minOverlap, $t->maxExcess, $t->maxMissing]);
    }

    public function testZeroAndOneHundredAreValidBoundaries(): void
    {
        $this->assertNotNull(DelineationThresholds::fromValues('0', '100', '0'));
    }

    #[DataProvider('notSetProvider')]
    public function testAnythingElseMeansNotSet(mixed $a, mixed $b, mixed $c): void
    {
        $this->assertNull(DelineationThresholds::fromValues($a, $b, $c));
    }

    /**
     * @return iterable<string, array{mixed, mixed, mixed}>
     */
    public static function notSetProvider(): iterable
    {
        yield 'untouched form' => ['', '', ''];

        yield 'absent' => [null, null, null];

        yield 'one missing' => ['60', '', '30'];

        yield 'over 100' => ['101', '20', '30'];

        yield 'negative' => ['60', '-1', '30'];

        yield 'not a number' => ['60', 'abc', '30'];

        yield 'decimal' => ['60.5', '20', '30'];

        yield 'array' => [['60'], '20', '30'];
    }

    public function testTheConstructorRejectsOutOfRangeValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DelineationThresholds(0, 100, 101);
    }

    public function testTheConstructorRejectsNegativeValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DelineationThresholds(-1, 0, 0);
    }

    public function testItIsReadFromTheVueEditorFormat(): void
    {
        $json = '{"success":{"type":"","url":""},"thresholds":{"1":{"minOverlap":60,"maxExcess":20,"maxMissing":30}}}';

        $t = DelineationThresholds::fromDestination($json);

        $this->assertNotNull($t);
        $this->assertSame([60, 20, 30], [$t->minOverlap, $t->maxExcess, $t->maxMissing]);
    }

    public function testAScenarioWithoutThresholdsIsNotSet(): void
    {
        $this->assertNull(DelineationThresholds::fromDestination('{"success":{"type":"","url":""}}'));
        $this->assertNull(DelineationThresholds::fromDestination(null));
        $this->assertNull(DelineationThresholds::fromDestination(''));
        $this->assertNull(DelineationThresholds::fromDestination('not json'));
        $this->assertNull(DelineationThresholds::fromDestination('"x"'));
    }

    public function testAnIncompleteEntryIsNotSet(): void
    {
        $this->assertNull(DelineationThresholds::fromDestination('{"thresholds":{"1":{"minOverlap":60,"maxExcess":20}}}'));
        $this->assertNull(DelineationThresholds::fromDestination('{"thresholds":{"1":"x"}}'));
    }

    public function testThePositionSelectsTheEntry(): void
    {
        $json = '{"thresholds":{"2":{"minOverlap":5,"maxExcess":6,"maxMissing":7}}}';

        $this->assertNull(DelineationThresholds::fromDestination($json));
        $this->assertSame(5, DelineationThresholds::fromDestination($json, 2)?->minOverlap);
    }

    public function testSavingKeepsTheScenarioAndTheOtherPositions(): void
    {
        $before = '{"success":{"type":"x","url":"u"},"failure":{"type":"y","url":""},'
            .'"thresholds":{"2":{"minOverlap":5,"maxExcess":6,"maxMissing":7}}}';

        $after = json_decode((string) DelineationThresholds::mergeIntoDestination($before, new DelineationThresholds(60, 20, 30)), true);

        $this->assertSame(['type' => 'x', 'url' => 'u'], $after['success']);
        $this->assertSame(['type' => 'y', 'url' => ''], $after['failure']);
        $this->assertSame(['minOverlap' => 5, 'maxExcess' => 6, 'maxMissing' => 7], $after['thresholds']['2']);
        $this->assertSame(['minOverlap' => 60, 'maxExcess' => 20, 'maxMissing' => 30], $after['thresholds']['1']);
    }

    public function testSavingAScenarioKeepsTheThresholdsOfOtherPositions(): void
    {
        $before = '{"success":{"type":"old","url":""},"thresholds":{"1":{"minOverlap":1,"maxExcess":2,"maxMissing":3}}}';
        $scenario = ['success' => ['type' => 'new', 'url' => ''], 'failure' => ['type' => 'repeat', 'url' => '']];

        $after = json_decode((string) DelineationThresholds::mergeIntoDestination($before, new DelineationThresholds(9, 8, 7), 1, $scenario), true);

        $this->assertSame('new', $after['success']['type']);
        $this->assertSame('repeat', $after['failure']['type']);
        $this->assertSame(9, $after['thresholds']['1']['minOverlap']);
    }

    public function testClearingRemovesOnlyThatPosition(): void
    {
        $before = '{"success":{"type":"x","url":""},"thresholds":{"1":{"minOverlap":1,"maxExcess":2,"maxMissing":3},'
            .'"2":{"minOverlap":4,"maxExcess":5,"maxMissing":6}}}';

        $after = json_decode((string) DelineationThresholds::mergeIntoDestination($before, null), true);

        $this->assertArrayNotHasKey('1', $after['thresholds']);
        $this->assertArrayHasKey('2', $after['thresholds']);
        $this->assertSame('x', $after['success']['type']);
    }

    public function testClearingTheLastThresholdsOfAnOtherwiseEmptyDestinationStoresNothing(): void
    {
        $before = DelineationThresholds::mergeIntoDestination(null, new DelineationThresholds(1, 2, 3));

        $this->assertNotNull($before);
        $this->assertNull(DelineationThresholds::mergeIntoDestination($before, null));
        $this->assertNull(DelineationThresholds::mergeIntoDestination('garbage', null));
    }

    public function testSavingOverAnUnreadableDestinationStartsFresh(): void
    {
        $after = DelineationThresholds::mergeIntoDestination('garbage', new DelineationThresholds(1, 2, 3));

        $this->assertSame(1, DelineationThresholds::fromDestination($after)?->minOverlap);
    }

    public function testTheRelationRowIsUpdatedAndRead(): void
    {
        $relation = (new CQuizRelQuestion())->setDestination('{"failure":{"type":"repeat","url":""}}');
        $this->assertNull(DelineationThresholds::fromRelation($relation));
        $this->assertNull(DelineationThresholds::fromRelation(null));

        DelineationThresholds::saveToRelation($relation, new DelineationThresholds(60, 20, 30));

        $this->assertSame(30, DelineationThresholds::fromRelation($relation)?->maxMissing);
        $this->assertStringContainsString('"repeat"', (string) $relation->getDestination());

        DelineationThresholds::saveToRelation($relation, null);
        $this->assertNull(DelineationThresholds::fromRelation($relation));
        $this->assertStringContainsString('"repeat"', (string) $relation->getDestination());
    }

    public function testTheTeacherFormIsReadAtTheDelineationPosition(): void
    {
        $t = DelineationThresholds::fromPost([
            'threadhold1' => [1 => '60', 2 => '1'],
            'threadhold2' => [1 => '20', 2 => '1'],
            'threadhold3' => [1 => '0', 2 => '1'],
        ]);

        $this->assertNotNull($t);
        $this->assertSame([60, 20, 0], [$t->minOverlap, $t->maxExcess, $t->maxMissing]);
    }

    public function testAnUntouchedOrTamperedTeacherFormMeansNotSet(): void
    {
        $this->assertNull(DelineationThresholds::fromPost([]));
        $this->assertNull(DelineationThresholds::fromPost(['threadhold1' => [1 => ''], 'threadhold2' => [1 => ''], 'threadhold3' => [1 => '']]));
        $this->assertNull(DelineationThresholds::fromPost(['threadhold1' => 'abc', 'threadhold2' => [1 => '1'], 'threadhold3' => [1 => '1']]));
        $this->assertNull(DelineationThresholds::fromPost(['threadhold1' => [1 => '1'], 'threadhold2' => [1 => '1'], 'threadhold3' => [2 => '1']]));
    }
}
