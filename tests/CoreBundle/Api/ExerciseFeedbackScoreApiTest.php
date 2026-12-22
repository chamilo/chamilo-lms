<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The feedback shown during the attempt and the final score must agree: the learner cannot be told "Incorrect" for an
 * answer that gets all the points (#9363, #5245).
 */
final class ExerciseFeedbackScoreApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const FEEDBACK_POPUP = 3;
    private const FILL_IN_BLANKS = 3;
    private const HOT_SPOT = 6;
    private const MATCHING_DRAGGABLE_COMBINATION = 25;

    private Course $course;
    private User $learner;
    private CQuiz $quiz;

    #[DataProvider('fillBlankProvider')]
    public function testFillInBlanks(string $expected, ?string $extra, string $typed, string $status): void
    {
        $question = $this->createQuestion(self::FILL_IN_BLANKS, $extra);
        $this->addAnswer($question, 'Type ['.$expected.'].::1:200:0@', 0, 1);

        $this->assertFeedbackMatchesFinalScore($question, ['blanks' => [1 => $typed]], $status);
    }

    /**
     * @return iterable<string, array{string, string|null, string, string}>
     */
    public static function fillBlankProvider(): iterable
    {
        yield 'case sensitive by default' => ['Input', null, 'input', 'incorrect'];

        yield 'case insensitive option' => ['Input', 'case:false', 'iNPUT', 'correct'];

        yield 'case insensitive option with accents' => ['Équation', 'case:false', 'éQUATION', 'correct'];

        yield 'second accepted spelling' => ['colour||color', null, 'color', 'correct'];

        yield 'accepted spelling, case insensitive' => ['Colour||Color', 'case:false', 'COLOR', 'correct'];

        yield 'spelling not accepted' => ['colour||color', null, 'colr', 'incorrect'];

        yield 'menu, right choice' => ['Lima|Paris', null, 'Lima', 'correct'];

        yield 'menu, wrong choice' => ['Lima|Paris', null, 'Paris', 'incorrect'];
    }

    public function testSwitchableBlanksInAnotherOrder(): void
    {
        $question = $this->createQuestion(self::FILL_IN_BLANKS);
        $this->addAnswer($question, 'Type [Lima] and [Paris].::0.5,0.5:200,200:0@1', 0, 1);

        $this->assertFeedbackMatchesFinalScore($question, ['blanks' => [1 => 'Paris', 2 => 'Lima']], 'correct');
    }

    public function testDraggableCombinationWithAnOptionLeftOver(): void
    {
        $question = $this->createQuestion(self::MATCHING_DRAGGABLE_COMBINATION);
        [$a, $b] = [$this->addAnswer($question, 'A', 0, 1), $this->addAnswer($question, 'B', 0, 2)];
        $this->addAnswer($question, 'C, matches nothing', 0, 3);
        $one = $this->addAnswer($question, '1', (int) $a->getIid(), 4);
        $two = $this->addAnswer($question, '2', (int) $b->getIid(), 5);

        $this->assertFeedbackMatchesFinalScore(
            $question,
            ['matching' => [(int) $one->getIid() => (int) $a->getIid(), (int) $two->getIid() => (int) $b->getIid()]],
            'correct',
        );
    }

    public function testDraggableCombinationWithTwoPromptsOnTheSameOption(): void
    {
        $question = $this->createQuestion(self::MATCHING_DRAGGABLE_COMBINATION);
        [$a, $b] = [$this->addAnswer($question, 'A', 0, 1), $this->addAnswer($question, 'B', 0, 2)];
        $prompts = [];
        foreach ([$a, $a, $b] as $index => $option) {
            $prompts[] = (int) $this->addAnswer($question, (string) ($index + 1), (int) $option->getIid(), $index + 3)->getIid();
        }

        // Two right pairs out of three are not an exact selection, although there are only two options
        $this->assertFeedbackMatchesFinalScore(
            $question,
            ['matching' => [$prompts[0] => (int) $a->getIid(), $prompts[1] => (int) $a->getIid(), $prompts[2] => (int) $a->getIid()]],
            'incorrect',
        );
    }

    public function testHotspot(): void
    {
        $question = $this->createQuestion(self::HOT_SPOT);
        $zone = $this->addAnswer($question, 'Zone', 0, 1, 1.0);
        $zone->setHotspotType('square')->setHotspotCoordinates('10;10|50|50');
        $this->getEntityManager()->flush();

        $this->assertFeedbackMatchesFinalScore(
            $question,
            ['points' => [['answerId' => (int) $zone->getIid(), 'x' => 30, 'y' => 30]]],
            'correct',
        );
    }

    public function testTheEditorKeepsTheLettersAndThePairsOfADraggableCombination(): void
    {
        $this->createQuiz();
        $token = $this->getUserToken();
        $url = '/api/exercise/questions/'.$this->quiz->getIid().'/editor';
        $payload = $this->editorPayload(['A', 'B', 'C'], ['1', '2', '3']);

        // Saved, then opened and saved again with one more pair: the letters came back as D and F in the report
        $questionId = 0;
        foreach ([3, 4] as $count) {
            $path = $url.($questionId > 0 ? '/'.$questionId : '');
            $saved = $this->request($token, 'POST', $path, $payload);
            $questionId = (int) $saved['questionId'];

            $opened = $this->request($token, 'GET', $url.'/'.$questionId);
            $letters = \array_slice(['A', 'B', 'C', 'D'], 0, $count);
            $this->assertSame($letters, array_column($opened['matchingOptions'], 'label'));
            $this->assertSame($letters, array_column($opened['matchingOptions'], 'answer'));
            $this->assertSame(\array_slice(['1', '2', '3', '4'], 0, $count), array_column($opened['matchingPairs'], 'answer'));
            $this->assertSame(
                array_column($opened['matchingOptions'], 'localId'),
                array_column($opened['matchingPairs'], 'optionLocalId'),
            );

            $payload['matchingOptions'] = [...$opened['matchingOptions'], ['localId' => 'new', 'answer' => 'D']];
            $payload['matchingPairs'] = [...$opened['matchingPairs'], ['answer' => '4', 'optionLocalId' => 'new', 'score' => 10]];
        }
    }

    /**
     * @param array<int, string> $options
     * @param array<int, string> $prompts
     *
     * @return array<string, mixed>
     */
    private function editorPayload(array $options, array $prompts): array
    {
        return [
            'type' => self::MATCHING_DRAGGABLE_COMBINATION,
            'title' => 'Match the numbers',
            'globalScore' => 10,
            'matchingOptions' => array_map(
                static fn (string $answer): array => ['localId' => 'option-'.$answer, 'answer' => $answer],
                $options,
            ),
            'matchingPairs' => array_map(
                static fn (string $answer, string $option): array => ['answer' => $answer, 'optionLocalId' => 'option-'.$option, 'score' => 10],
                $prompts,
                $options,
            ),
        ];
    }

    private function createQuiz(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->course = $this->createCourse('Feedback score '.$suffix);
        $this->learner = $this->createUser('score_'.$suffix);
        $this->course->addUserAsStudent($this->learner);

        $this->quiz = (new CQuiz())
            ->setTitle('Feedback score '.$suffix)
            ->setFeedbackType(self::FEEDBACK_POPUP)
            ->setMaxAttempt(0)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($this->quiz);
        $this->getEntityManager()->flush();
    }

    private function createQuestion(int $type, ?string $extra = null): CQuizQuestion
    {
        $this->createQuiz();
        $question = (new CQuizQuestion())
            ->setQuestion('Question')
            ->setType($type)
            ->setExtra($extra)
            ->setPonderation(1.0)
            ->setPosition(1)
            ->setLevel(1)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
        $this->getEntityManager()->persist(
            (new CQuizRelQuestion())->setQuiz($this->quiz)->setQuestion($question)->setQuestionOrder(1),
        );
        $this->getEntityManager()->flush();

        return $question;
    }

    private function addAnswer(CQuizQuestion $question, string $text, int $correct, int $position, float $weight = 0.0): CQuizAnswer
    {
        $answer = (new CQuizAnswer())
            ->setQuestion($question)
            ->setAnswer($text)
            ->setComment('')
            ->setCorrect($correct)
            ->setPonderation($weight)
            ->setPosition($position)
        ;
        $this->getEntityManager()->persist($answer);
        $this->getEntityManager()->flush();

        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function assertFeedbackMatchesFinalScore(CQuizQuestion $question, array $answer, string $status): void
    {
        $token = $this->getUserTokenFromUser($this->learner);
        $url = '/api/exercise/runtime/'.$this->quiz->getIid().'/attempt';
        $attemptUrl = $url.'/'.$this->request($token, 'POST', $url, ['exerciseId' => (int) $this->quiz->getIid()])['attemptId'];

        $feedback = $this->request($token, 'POST', $attemptUrl.'/answer', [
            'questionId' => (int) $question->getIid(),
            'answer' => $answer,
            'navigationAction' => 'finish',
        ])['feedback'];
        $finished = $this->request($token, 'POST', $attemptUrl.'/finish', ['confirmedSavedAnswers' => true]);

        $this->assertSame('correct' === $status ? 1.0 : 0.0, (float) $finished['score'], 'Final score');
        $this->assertSame($status, $feedback['status'], 'Feedback shown during the attempt');
        $this->assertSame((float) $finished['score'], (float) $feedback['score']);
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array<string, mixed>
     */
    private function request(string $token, string $method, string $path, array $json = []): array
    {
        $response = $this->createClientWithCredentials($token)->request(
            $method,
            $path.'?cid='.$this->course->getId().'&sid=0&gid=0',
            'GET' === $method ? [] : ['json' => $json],
        );
        $this->assertResponseIsSuccessful();

        return $response->toArray();
    }
}
