<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Service\Exercise\SelectWordsQuestion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fill in the blanks, matching, ordering, hotspot and the word selection or simple true/false variants carry their
 * structure in the answer rows, so what the editor stores is what the marking and the report read back later.
 */
final class ExerciseQuestionEditorSpecialTypesApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use ExerciseQuestionEditorApiTestTrait;

    private const UNIQUE = 1;
    private const FILL_BLANKS = 3;
    private const MATCHING = 4;
    private const HOTSPOT = 6;
    private const HOTSPOT_DELINEATION = 8;
    private const MEDIA = 15;
    private const DRAGGABLE = 18;
    private const ANNOTATION = 20;
    private const MATCHING_COMBINATION = 24;
    private const HOTSPOT_COMBINATION = 26;
    private const FILL_BLANKS_COMBINATION = 27;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function testFillInTheBlanksStoresTheTextWeightsAndSizesInOneAnswer(): void
    {
        $f = $this->createContext('qes_blanks');

        $response = $this->save($f, [
            'type' => self::FILL_BLANKS,
            'title' => 'Colours',
            'fillBlanksText' => 'The [ sky ] is [blue] and the sea is [deep||dark]',
            'fillBlanksSeparator' => 0,
            'fillBlanksSwitchable' => true,
            'fillBlanksComment' => 'Look outside',
            'fillBlankItems' => [['score' => 2, 'inputSize' => 10], ['score' => 3, 'inputSize' => 100], ['score' => 1.5, 'inputSize' => 5000]],
        ]);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $question = $this->question((int) $response['data']['questionId']);
        $this->assertEquals(6.5, $question->getPonderation(), 'The question is worth the sum of its blanks.');
        $answers = $this->answersOf($question);
        $this->assertCount(1, $answers);
        $this->assertSame('The [sky] is [blue] and the sea is [deep||dark]::2,3,1.5:40,100,800:0@1', $answers[0]->getAnswer(), 'Blanks are trimmed, weights listed, sizes clamped to 40..800, the switchable flag kept.');
        $this->assertSame('Look outside', $answers[0]->getComment());
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid());
        $this->assertSame('The [sky] is [blue] and the sea is [deep||dark]', $opened['data']['fillBlanksText']);
        $this->assertSame(['sky', 'blue', 'deep||dark'], array_column($opened['data']['fillBlankItems'], 'answer'));
        $this->assertEquals([2, 3, 1.5], array_column($opened['data']['fillBlankItems'], 'score'));
        $this->assertSame([40, 100, 800], array_column($opened['data']['fillBlankItems'], 'inputSize'));
        $this->assertTrue($opened['data']['fillBlanksSwitchable']);
        $this->assertSame(0, $opened['data']['fillBlanksSeparator']);
    }

    public function testFillInTheBlanksCanIgnoreTheCase(): void
    {
        $f = $this->createContext('qes_blanks_case');
        $form = ['type' => self::FILL_BLANKS, 'title' => 'Case', 'fillBlanksText' => 'A [Word]', 'fillBlankItems' => [['score' => 1]]];

        $strict = $this->save($f, $form);
        $loose = $this->save($f, ['title' => 'Loose', 'fillBlanksCaseInsensitive' => true] + $form);

        $this->assertNull($this->question((int) $strict['data']['questionId'])->getExtra());
        $this->assertSame('case:false', $this->question((int) $loose['data']['questionId'])->getExtra());
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$loose['data']['questionId']);
        $this->assertTrue($opened['data']['fillBlanksCaseInsensitive']);
    }

    public function testFillInTheBlanksHonoursTheChosenMarkerAndTheCombinationScore(): void
    {
        $f = $this->createContext('qes_blanks_marker');

        $braces = $this->save($f, ['type' => self::FILL_BLANKS, 'title' => 'Braces', 'fillBlanksText' => 'Pick {Mars} and [not a blank]', 'fillBlanksSeparator' => 1, 'fillBlankItems' => [['score' => 4]]]);
        $combination = $this->save($f, ['type' => self::FILL_BLANKS_COMBINATION, 'title' => 'All or nothing', 'globalScore' => 6, 'fillBlanksText' => 'A [one] B [two]', 'fillBlankItems' => [['score' => 9], ['score' => 9]]]);

        $this->assertSame(201, $braces['status'], json_encode($braces['data']));
        $this->assertSame('Pick {Mars} and [not a blank]::4:200:1@', $this->answersOf($this->question((int) $braces['data']['questionId']))[0]->getAnswer(), 'Only the chosen marker defines a blank.');
        $this->assertSame(201, $combination['status'], json_encode($combination['data']));
        $stored = $this->question((int) $combination['data']['questionId']);
        $this->assertEquals(6, $stored->getPonderation());
        $this->assertSame('A [one] B [two]::0,0:200,200:0@', $this->answersOf($stored)[0]->getAnswer(), 'The blanks of an all-or-nothing question carry no weight of their own.');
    }

    /**
     * @param array<string, mixed> $form
     */
    #[DataProvider('invalidFillBlanks')]
    public function testAnIncompleteFillInTheBlanksFormIsRefused(array $form): void
    {
        $f = $this->createContext('qes_blanks_bad');

        $this->assertSame(400, $this->save($f, $form)['status']);
        $this->assertSame(0, $this->questionCount($f['quiz']));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidFillBlanks(): iterable
    {
        yield 'no text' => [['type' => self::FILL_BLANKS, 'title' => 'No text', 'fillBlanksText' => ' <p> </p>']];

        yield 'no blank' => [['type' => self::FILL_BLANKS, 'title' => 'No blank', 'fillBlanksText' => 'Just text', 'fillBlankItems' => []]];

        yield 'no blank with the chosen marker' => [['type' => self::FILL_BLANKS, 'title' => 'Wrong marker', 'fillBlanksText' => 'A [blank]', 'fillBlanksSeparator' => 2]];

        yield 'zero weights' => [['type' => self::FILL_BLANKS, 'title' => 'No score', 'fillBlanksText' => 'A [blank]', 'fillBlankItems' => [['score' => 0]]]];

        yield 'combination without any blank' => [['type' => self::FILL_BLANKS_COMBINATION, 'title' => 'No blank', 'globalScore' => 6, 'fillBlanksText' => 'Just text']];

        yield 'combination without global score' => [['type' => self::FILL_BLANKS_COMBINATION, 'title' => 'No score', 'globalScore' => 0, 'fillBlanksText' => 'A [blank]']];
    }

    public function testMatchingStoresTheOptionsFirstThenEachPairPointingAtItsOption(): void
    {
        $f = $this->createContext('qes_matching');

        $response = $this->save($f, [
            'type' => self::MATCHING,
            'title' => 'Match',
            'matchingOptions' => [['localId' => 'a', 'answer' => 'Animal'], ['localId' => 'p', 'answer' => 'Plant'], ['localId' => 'x', 'answer' => '  ']],
            'matchingPairs' => [['answer' => 'Cat', 'optionLocalId' => 'a', 'score' => 3, 'comment' => 'Meow'], ['answer' => 'Rose', 'optionLocalId' => 'p', 'score' => 2], ['answer' => 'Dog', 'optionLocalId' => 'a', 'score' => 1], ['answer' => '', 'optionLocalId' => 'a', 'score' => 5]],
        ]);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $question = $this->question((int) $response['data']['questionId']);
        $this->assertEquals(6, $question->getPonderation(), 'The question is worth the sum of its pairs; empty rows are ignored.');
        $answers = $this->answersOf($question);
        $this->assertSame(['Animal', 'Plant', 'Cat', 'Rose', 'Dog'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers));
        $animal = (int) $answers[0]->getIid();
        $plant = (int) $answers[1]->getIid();
        $this->assertSame([0, 0, $animal, $plant, $animal], array_map(static fn (CQuizAnswer $a): int => $a->getCorrect(), $answers), 'Each pair stores the row id of its option.');
        $this->assertEquals([0, 0, 3, 2, 1], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $answers));
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid());
        $this->assertSame(['Animal', 'Plant'], array_column($opened['data']['matchingOptions'], 'answer'));
        $this->assertSame(['Cat', 'Rose', 'Dog'], array_column($opened['data']['matchingPairs'], 'answer'));
        $this->assertSame(array_column($opened['data']['matchingOptions'], 'localId')[0], $opened['data']['matchingPairs'][0]['optionLocalId']);
    }

    public function testAMatchingCombinationIsScoredAsAWhole(): void
    {
        $f = $this->createContext('qes_matching_all');

        $response = $this->save($f, [
            'type' => self::MATCHING_COMBINATION,
            'title' => 'All pairs',
            'globalScore' => 8,
            'matchingOptions' => [['localId' => 'a', 'answer' => 'Animal'], ['localId' => 'p', 'answer' => 'Plant']],
            'matchingPairs' => [['answer' => 'Cat', 'optionLocalId' => 'a', 'score' => 1], ['answer' => 'Rose', 'optionLocalId' => 'p', 'score' => 1]],
        ]);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $stored = $this->question((int) $response['data']['questionId']);
        $this->assertEquals(8, $stored->getPonderation());
        $this->assertEquals([0, 0, 0, 0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $this->answersOf($stored)), 'The pairs of an all-or-nothing matching carry no score of their own.');
    }

    /**
     * @param array<string, mixed> $form
     */
    #[DataProvider('invalidMatching')]
    public function testAnIncompleteMatchingFormIsRefused(array $form): void
    {
        $f = $this->createContext('qes_matching_bad');

        $this->assertSame(400, $this->save($f, $form)['status']);
        $this->assertSame(0, $this->questionCount($f['quiz']));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidMatching(): iterable
    {
        $options = [['localId' => 'a', 'answer' => 'Animal'], ['localId' => 'p', 'answer' => 'Plant']];
        $pairs = [['answer' => 'Cat', 'optionLocalId' => 'a', 'score' => 1], ['answer' => 'Rose', 'optionLocalId' => 'p', 'score' => 1]];

        yield 'one option' => [['type' => self::MATCHING, 'title' => 'Few options', 'matchingOptions' => [$options[0]], 'matchingPairs' => $pairs]];

        yield 'one pair' => [['type' => self::MATCHING, 'title' => 'Few pairs', 'matchingOptions' => $options, 'matchingPairs' => [$pairs[0]]]];

        yield 'pair of an unknown option' => [['type' => self::MATCHING, 'title' => 'Lost pair', 'matchingOptions' => $options, 'matchingPairs' => [$pairs[0], ['answer' => 'Oak', 'optionLocalId' => 'zzz', 'score' => 1]]]];

        yield 'no score' => [['type' => self::MATCHING, 'title' => 'No score', 'matchingOptions' => $options, 'matchingPairs' => [['answer' => 'Cat', 'optionLocalId' => 'a'], ['answer' => 'Rose', 'optionLocalId' => 'p']]]];
    }

    public function testOrderingStoresNumberedSlotsThenTheItemsWithTheirTargetPosition(): void
    {
        $f = $this->createContext('qes_draggable');

        $response = $this->save($f, [
            'type' => self::DRAGGABLE,
            'title' => 'Put in order',
            'matchingOrientation' => 'v',
            'draggableItems' => [['answer' => 'Second', 'targetPosition' => 2, 'score' => 2, 'comment' => 'later'], ['answer' => 'First', 'targetPosition' => 1, 'score' => 3], ['answer' => '', 'targetPosition' => 3, 'score' => 9]],
        ]);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $question = $this->question((int) $response['data']['questionId']);
        $this->assertEquals(5, $question->getPonderation());
        $answers = $this->answersOf($question);
        $this->assertSame(['1', '2', 'Second', 'First'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers));
        $this->assertSame([0, 0, 2, 1], array_map(static fn (CQuizAnswer $a): int => $a->getCorrect(), $answers));
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid());
        $this->assertSame(['Second', 'First'], array_column($opened['data']['draggableItems'], 'answer'));
        $this->assertSame([2, 1], array_column($opened['data']['draggableItems'], 'targetPosition'));
        $this->assertSame('v', $opened['data']['matchingOrientation'], 'The orientation of an ordering question is kept.');
    }

    public function testAnIncompleteOrderingFormIsRefused(): void
    {
        $f = $this->createContext('qes_draggable_bad');
        $item = static fn (string $answer, int $target, float $score): array => ['answer' => $answer, 'targetPosition' => $target, 'score' => $score];

        $this->assertSame(400, $this->save($f, ['type' => self::DRAGGABLE, 'title' => 'One', 'draggableItems' => [$item('A', 1, 1)]])['status']);
        $this->assertSame(400, $this->save($f, ['type' => self::DRAGGABLE, 'title' => 'Off target', 'draggableItems' => [$item('A', 1, 1), $item('B', 5, 1)]])['status']);
        $this->assertSame(400, $this->save($f, ['type' => self::DRAGGABLE, 'title' => 'No score', 'draggableItems' => [$item('A', 1, 0), $item('B', 2, 0)]])['status']);
        $this->assertSame(0, $this->questionCount($f['quiz']));
    }

    public function testAHotspotQuestionNeedsItsImageAndStoresTheZonesWithTheirShape(): void
    {
        $f = $this->createContext('qes_hotspot');
        $zones = [
            ['answer' => 'Zone A', 'hotspotType' => 'square', 'coordinates' => '10;10|50|50', 'score' => 3, 'comment' => 'north'],
            ['answer' => 'Zone B', 'hotspotType' => 'circle', 'coordinates' => '80;80|20', 'score' => 2],
            ['answer' => 'Unplaced', 'hotspotType' => 'square', 'coordinates' => '0;0|0|0', 'score' => 9],
        ];
        $form = ['type' => self::HOTSPOT, 'title' => 'Click', 'hotspotItems' => $zones];

        $noImage = $this->save($f, $form);
        $this->assertSame(400, $noImage['status'], 'A new hotspot question needs its image.');
        $this->assertStringContainsString('select an image', json_encode($noImage['data']), 'The teacher is told to choose an image.');
        $this->assertSame(400, $this->save($f, $form + ['hotspotImageData' => base64_encode('not an image'), 'hotspotImageMimeType' => 'image/png'])['status']);
        $this->assertSame(400, $this->save($f, $form + ['hotspotImageData' => self::PNG, 'hotspotImageMimeType' => 'application/pdf'])['status']);
        $this->assertSame(400, $this->save($f, $form + ['hotspotImageData' => self::PNG, 'hotspotImageMimeType' => 'image/png', 'hotspotImageName' => 'map.exe'])['status']);
        $this->assertSame(0, $this->questionCount($f['quiz']));

        $response = $this->save($f, $form + ['hotspotImageData' => self::PNG, 'hotspotImageMimeType' => 'image/png', 'hotspotImageName' => '../map.png']);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $question = $this->question((int) $response['data']['questionId']);
        $this->assertEquals(5, $question->getPonderation(), 'Zones that were never drawn are ignored.');
        $answers = $this->answersOf($question);
        $this->assertSame(['Zone A', 'Zone B'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers));
        $this->assertSame(['square', 'circle'], array_map(static fn (CQuizAnswer $a): ?string => $a->getHotspotType(), $answers));
        $this->assertSame(['10;10|50|50', '80;80|20'], array_map(static fn (CQuizAnswer $a): ?string => $a->getHotspotCoordinates(), $answers));
        $this->assertNotSame('', $response['data']['hotspotImageUrl'], 'The saved image is served back.');
        $this->assertSame(['Zone A', 'Zone B'], array_column($response['data']['hotspotItems'], 'answer'));

        $edited = $this->save($f, ['type' => self::HOTSPOT, 'title' => 'Click, edited', 'hotspotItems' => [$zones[0]]], (int) $response['data']['questionId']);
        $this->assertSame(201, $edited['status'], 'The image is only required on creation.');
        $this->assertEquals(3, $this->question((int) $response['data']['questionId'])->getPonderation());
    }

    public function testIncompleteHotspotFormsAreRefused(): void
    {
        $f = $this->createContext('qes_hotspot_bad');
        $image = ['hotspotImageData' => self::PNG, 'hotspotImageMimeType' => 'image/png'];
        $zone = ['answer' => 'Zone', 'hotspotType' => 'square', 'coordinates' => '10;10|50|50', 'score' => 3];

        $this->assertSame(400, $this->save($f, ['type' => self::HOTSPOT, 'title' => 'No zone', 'hotspotItems' => []] + $image)['status']);
        $this->assertSame(400, $this->save($f, ['type' => self::HOTSPOT, 'title' => 'No score', 'hotspotItems' => [['score' => 0] + $zone]] + $image)['status']);
        $this->assertSame(400, $this->save($f, ['type' => self::HOTSPOT_COMBINATION, 'title' => 'No global score', 'globalScore' => 0, 'hotspotItems' => [$zone]] + $image)['status']);
        $this->assertSame(0, $this->questionCount($f['quiz']));
        $combination = $this->save($f, ['type' => self::HOTSPOT_COMBINATION, 'title' => 'All zones', 'globalScore' => 7, 'hotspotItems' => [$zone, ['answer' => 'Other'] + $zone]] + $image);
        $this->assertSame(201, $combination['status'], json_encode($combination['data']));
        $stored = $this->question((int) $combination['data']['questionId']);
        $this->assertEquals(7, $stored->getPonderation());
        $this->assertEquals([0, 0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $this->answersOf($stored)), 'The zones of an all-or-nothing hotspot carry no score of their own.');
    }

    public function testAnAnnotationQuestionNeedsItsImageAndAScore(): void
    {
        $f = $this->createContext('qes_annotation');
        $form = ['type' => self::ANNOTATION, 'title' => 'Mark the map', 'score' => 4];

        $this->assertSame(400, $this->save($f, $form)['status'], 'A new annotation question needs its image.');
        $this->assertSame(400, $this->save($f, ['score' => 0, 'annotationImageData' => self::PNG, 'annotationImageMimeType' => 'image/png'] + $form)['status']);
        $created = $this->save($f, $form + ['annotationImageData' => self::PNG, 'annotationImageMimeType' => 'image/png', 'annotationImageName' => 'map.png']);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $this->assertEquals(4, $this->question((int) $created['data']['questionId'])->getPonderation());
        $this->assertNotSame('', $created['data']['annotationImageUrl']);
    }

    public function testAWordSelectionQuestionKeepsItsWordsGroupsAndCannotChangeFormat(): void
    {
        $f = $this->createContext('qes_words');
        $form = ['type' => self::MATCHING, 'title' => 'Pick the nouns', 'selectWords' => true, 'score' => 4, 'wordText' => 'Cats chase small mice', 'wordGroups' => ['Noun'], 'wordAssignments' => [1, 0, 0, 1]];

        $created = $this->save($f, $form);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $question = $this->question((int) $created['data']['questionId']);
        $this->assertEquals(4, $question->getPonderation());
        $this->assertSame([SelectWordsQuestion::UNMARKED, 'Noun'], \array_slice(array_column($this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid())['data']['matchingOptions'], 'answer'), 0, 2));
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid())['data'];
        $this->assertTrue($opened['selectWords']);
        $this->assertSame('Cats chase small mice', $opened['wordText']);
        $this->assertSame(['Noun'], $opened['wordGroups']);
        $this->assertSame([1, 0, 0, 1], $opened['wordAssignments']);

        $asPlainMatching = $this->save($f, ['selectWords' => false] + $form, (int) $created['data']['questionId']);
        $this->assertSame(400, $asPlainMatching['status'], 'The format of an existing question cannot be changed.');
    }

    /**
     * @param array<string, mixed> $form
     */
    #[DataProvider('invalidWordSelections')]
    public function testAnInvalidWordSelectionIsRefused(array $form): void
    {
        $f = $this->createContext('qes_words_bad');

        $this->assertSame(400, $this->save($f, $form)['status']);
        $this->assertSame(0, $this->questionCount($f['quiz']));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidWordSelections(): iterable
    {
        $base = ['type' => self::MATCHING, 'title' => 'Words', 'selectWords' => true, 'score' => 4, 'wordText' => 'Cats chase mice', 'wordGroups' => ['Noun'], 'wordAssignments' => [1, 0, 1]];

        yield 'not the matching type' => [['type' => self::UNIQUE] + $base];

        yield 'no score' => [['score' => 0] + $base];

        yield 'one word' => [['wordText' => 'Cats', 'wordAssignments' => [1]] + $base];

        yield 'assignments do not match the words' => [['wordAssignments' => [1, 0]] + $base];

        yield 'no group' => [['wordGroups' => []] + $base];

        yield 'duplicate groups' => [['wordGroups' => ['Noun', 'noun']] + $base];

        yield 'word of an unknown group' => [['wordAssignments' => [1, 0, 7]] + $base];

        yield 'no word marked' => [['wordAssignments' => [0, 0, 0]] + $base];
    }

    public function testASimpleTrueFalseQuestionUsesTheCourseLanguageLabels(): void
    {
        $f = $this->createContext('qes_simple_tf');
        $form = ['type' => self::UNIQUE, 'title' => 'The sky is blue', 'simpleTrueFalse' => true, 'score' => 2, 'answers' => [['answer' => 'ignored', 'correct' => true, 'position' => 1, 'comment' => 'Look up'], ['answer' => 'also ignored', 'correct' => false, 'position' => 2]]];

        $created = $this->save($f, $form);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $question = $this->question((int) $created['data']['questionId']);
        $this->assertEquals(2, $question->getPonderation());
        $answers = $this->answersOf($question);
        $this->assertCount(2, $answers);
        $this->assertNotContains('ignored', array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers), 'The two answers are the fixed True and False labels.');
        $this->assertSame([1, 0], array_map(static fn (CQuizAnswer $a): int => $a->getCorrect(), $answers));
        $this->assertEquals([2, 0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $answers));
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid());
        $this->assertTrue($opened['data']['simpleTrueFalse']);

        $flipped = $this->save($f, ['answers' => [['answer' => 'x', 'correct' => false, 'position' => 1], ['answer' => 'y', 'correct' => true, 'position' => 2]]] + $form, (int) $created['data']['questionId']);
        $this->assertSame(201, $flipped['status']);
        $this->assertSame([0, 1], array_map(static fn (CQuizAnswer $a): int => $a->getCorrect(), $this->answersOf($this->question((int) $created['data']['questionId']))), 'The labels stay; only the correct one changes.');
    }

    public function testASimpleTrueFalseQuestionNeedsTwoAnswersOneOfThemCorrectAndAScore(): void
    {
        $f = $this->createContext('qes_simple_tf_bad');
        $form = ['type' => self::UNIQUE, 'title' => 'Bad', 'simpleTrueFalse' => true, 'score' => 2, 'answers' => [['answer' => 'a', 'correct' => true, 'position' => 1], ['answer' => 'b', 'correct' => false, 'position' => 2]]];

        $this->assertSame(400, $this->save($f, ['score' => 0] + $form)['status']);
        $this->assertSame(400, $this->save($f, ['answers' => [['answer' => 'a', 'correct' => true, 'position' => 1]]] + $form)['status'], 'Two answers are required.');
        $this->assertSame(400, $this->save($f, ['answers' => [['answer' => 'a', 'correct' => true, 'position' => 1], ['answer' => 'b', 'correct' => true, 'position' => 2]]] + $form)['status'], 'Exactly one is correct.');
        $this->assertSame(400, $this->save($f, ['type' => 2] + $form)['status']);
        $plain = $this->save($f, ['simpleTrueFalse' => false] + $form + [], null);
        $this->assertSame(201, $plain['status'], 'A plain unique answer question is fine.');
        $this->assertSame(400, $this->save($f, $form, (int) $plain['data']['questionId'])['status'], 'An ordinary question cannot be turned into a simple true/false one.');
    }

    public function testAMediaQuestionIsStructuralAndWorthNoPoints(): void
    {
        $f = $this->createContext('qes_media');

        $created = $this->save($f, ['type' => self::MEDIA, 'title' => 'Read this text', 'description' => '<p>A long passage</p>', 'score' => 5]);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $question = $this->question((int) $created['data']['questionId']);
        $this->assertEquals(0, $question->getPonderation());
        $this->assertSame('<p>A long passage</p>', $question->getDescription());
        $this->assertCount(0, $this->answersOf($question));
    }

    public function testAHotspotDelineationNeedsAnAdaptiveExerciseWithTheScenarioSetting(): void
    {
        $f = $this->createContext('qes_delineation');
        $f['quiz']->setFeedbackType(1);
        $this->getEntityManager()->flush();
        $form = [
            'type' => self::HOTSPOT_DELINEATION,
            'title' => 'Outline the organ',
            'hotspotImageData' => self::PNG,
            'hotspotImageMimeType' => 'image/png',
            'hotspotItems' => [['hotspotType' => 'delineation', 'coordinates' => '10;10|30;10|30;30', 'score' => 6], ['hotspotType' => 'oar', 'coordinates' => '50;50|60;50|60;60', 'score' => 5]],
        ];

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('exercise.enable_quiz_scenario', 'false');
        $this->assertSame(400, $this->save($f, $form)['status'], 'The scenario setting is off.');

        $settings->updateSetting('exercise.enable_quiz_scenario', 'true');
        $created = $this->save($f, $form);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $question = $this->question((int) $created['data']['questionId']);
        $this->assertEquals(6, $question->getPonderation(), 'An area to avoid is never worth points.');
        $answers = $this->answersOf($question);
        $this->assertSame(['delineation', 'Area to avoid', 'noerror'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers), 'The editor adds the fixed "no error" answer.');
        $this->assertSame(['delineation', 'oar', 'noerror'], array_map(static fn (CQuizAnswer $a): ?string => $a->getHotspotType(), $answers));
        $createForm = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor?type='.self::HOTSPOT_DELINEATION);
        $this->assertTrue($createForm['data']['canUseHotspotDelineationScenario'], 'The create form offers the scenario.');
        $settings->updateSetting('exercise.enable_quiz_scenario', 'false');
        $off = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor?type='.self::HOTSPOT_DELINEATION);
        $this->assertSame(400, $off['status'], 'With the scenario off the create form is refused too.');
        $settings->updateSetting('exercise.enable_quiz_scenario', 'true');
        $this->assertEquals([6, 0, 0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $answers), 'Even a scored area to avoid is worth nothing.');
        $this->assertSame(400, $this->save($f, ['hotspotItems' => [['hotspotType' => 'square', 'coordinates' => '10;10|30|30', 'score' => 4, 'answer' => 'Plain zone']]] + $form)['status'], 'A delineation is required, a scored zone of another shape does not replace it.');
    }
}
