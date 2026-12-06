<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionEditor;
use Chamilo\CoreBundle\Service\Exercise\SelectWordsQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class SelectWordsQuestionTest extends TestCase
{
    public function testRepeatedWordsAreDistinctAndPlainTextIsEscaped(): void
    {
        $data = $this->payload();
        $data->wordText = 'cat <tag> cat';
        $data->wordAssignments = [1, 0, 2];
        SelectWordsQuestion::normalize($data);
        self::assertSame(['cat', '&lt;tag&gt;', 'cat'], array_column($data->matchingPairs, 'answer'));
        self::assertSame(['group-1', 'group-0', 'group-2'], array_column($data->matchingPairs, 'optionLocalId'));
        self::assertSame([5.0, 0.0, 5.0], array_column($data->matchingPairs, 'score'));
        $question = (new CQuizQuestion())->setType(4)->setExtra(SelectWordsQuestion::MARKER);
        SelectWordsQuestion::prepareResponse($data, $question);
        self::assertSame('cat <tag> cat', $data->wordText);
        self::assertSame([1, 0, 2], $data->wordAssignments);
        self::assertSame(['Nouns', 'Verbs'], $data->wordGroups);
    }

    public function testEmptyIncorrectAndExtraSelections(): void
    {
        $rows = $this->rows();
        self::assertSame(10.0, SelectWordsQuestion::score($rows, [20 => 11, 22 => 12], 10.0));
        self::assertSame(10.0, SelectWordsQuestion::score($rows, [20 => 11, 21 => 10, 22 => 12], 10.0));
        self::assertSame(5.0, SelectWordsQuestion::score($rows, [20 => 11, 22 => 12, 21 => 11], 10.0));
        self::assertSame(5.0, SelectWordsQuestion::score($rows, [20 => 11, 22 => 11], 10.0));
        self::assertSame(0.0, SelectWordsQuestion::score($rows, [20 => 12, 22 => 11], 10.0));
        self::assertSame(0.0, SelectWordsQuestion::score($rows, [], 10.0));
        self::assertSame(0.0, SelectWordsQuestion::score($rows, [21 => 11], 10.0));
        self::assertSame(0.0, SelectWordsQuestion::score($rows, [20 => 11], 0.01));
    }

    public function testInvalidDefinitionsAreRejected(): void
    {
        foreach (['type', 'empty', 'duplicate', 'unmarked', 'unknown', 'noninteger', 'score', 'length', 'count'] as $case) {
            $data = $this->payload();

            switch ($case) {
                case 'type':
                    $data->type = 1;

                    break;

                case 'empty':
                    $data->wordGroups = [];

                    break;

                case 'duplicate':
                    $data->wordGroups = ['Nouns', 'nouns'];

                    break;

                case 'unmarked':
                    $data->wordAssignments = [0, 0, 0];

                    break;

                case 'unknown':
                    $data->wordAssignments = [1, 3, 2];

                    break;

                case 'noninteger':
                    // Untyped like a JSON payload, so the invalid value reaches normalize().
                    $data->wordAssignments = json_decode('[1, "0", 2]', true);

                    break;

                case 'score':
                    $data->score = 0;

                    break;

                case 'length':
                    $data->wordText = str_repeat('a', 5001);

                    break;

                case 'count':
                    $data->wordAssignments = [1, 2];

                    break;
            }

            try {
                SelectWordsQuestion::normalize($data);
                self::fail('Invalid definition accepted: '.$case);
            } catch (BadRequestHttpException) {
                self::assertTrue(true);
            }
        }
    }

    public function testOrdinaryMatchingIsNotMarked(): void
    {
        $question = (new CQuizQuestion())->setType(4);
        self::assertFalse(SelectWordsQuestion::isMarked($question));
        $question->setExtra(SelectWordsQuestion::MARKER);
        self::assertTrue(SelectWordsQuestion::isMarked($question));
        $question->setType(1);
        self::assertFalse(SelectWordsQuestion::isMarked($question));
    }

    private function payload(): ExerciseQuestionEditor
    {
        $data = new ExerciseQuestionEditor();
        $data->type = 4;
        $data->selectWords = true;
        $data->score = 10.0;
        $data->wordText = 'cat and cat';
        $data->wordGroups = ['Nouns', 'Verbs'];
        $data->wordAssignments = [1, 0, 2];

        return $data;
    }

    private function rows(): array
    {
        return [
            ['iid' => 10, 'correct' => 0, 'position' => 1],
            ['iid' => 11, 'correct' => 0, 'position' => 2],
            ['iid' => 12, 'correct' => 0, 'position' => 3],
            ['iid' => 20, 'correct' => 11, 'position' => 4],
            ['iid' => 21, 'correct' => 10, 'position' => 5],
            ['iid' => 22, 'correct' => 12, 'position' => 6],
        ];
    }
}
