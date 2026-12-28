<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestionCategory;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The immediate feedback modes show a result while the attempt is still open. That must neither let the learner fix an
 * answer after reading its result (#9752), nor raise the percentage by dropping the questions left empty (#9982).
 */
final class ExerciseImmediateFeedbackApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const FEEDBACK_DIRECT = 1;
    private const FEEDBACK_POPUP = 3;
    private const FEEDBACK_PROGRESSIVE_ADAPTIVE = 4;
    private const TYPE_UNIQUE = 1;
    private const TYPE_FREE = 5;

    private Course $course;
    private User $learner;
    private CQuiz $quiz;
    private int $attemptId;

    /**
     * @var array<int, array{id: int, right: int, wrong: int}>
     */
    private array $questions = [];

    public function testUnansweredQuestionsCountInTheMaximumScoreOfThePopupMode(): void
    {
        $this->startAttempt(self::FEEDBACK_POPUP, 5);

        $this->answer(0, ['choice' => $this->questions[0]['right']], 'next');
        foreach ([1, 2, 3, 4] as $index) {
            $this->answer($index, [], 'next');
        }

        $this->assertFinishedWith(1.0, 5.0);
    }

    public function testUnansweredQuestionsCountInTheMaximumScoreOfTheDirectMode(): void
    {
        $this->startAttempt(self::FEEDBACK_DIRECT, 5);

        $this->answer(0, ['choice' => $this->questions[0]['right']], 'next');
        foreach ([1, 2, 3, 4] as $index) {
            $this->answer($index, [], 'next');
        }

        $this->assertFinishedWith(1.0, 5.0);
        $this->assertCount(5, $this->resultQuestionIds(), 'The result page must list the questions behind the score.');
    }

    public function testQuestionsNeverOpenedCountInTheMaximumScoreWhenThereIsNoScenario(): void
    {
        // The time ran out on the first question: the learner did not reach the others, but nothing made them skippable
        $this->startAttempt(self::FEEDBACK_DIRECT, 3);

        $this->answer(0, ['choice' => $this->questions[0]['right']], 'next');

        $this->assertFinishedWith(1.0, 3.0);
    }

    public function testQuestionsSkippedByAScenarioStayOutButTheEmptyReachedOnesCount(): void
    {
        $this->startAttempt(self::FEEDBACK_DIRECT, 4, scenario: true);

        // Right answer on the first question jumps to the third one: the second one was never offered
        $feedback = $this->answer(0, ['choice' => $this->questions[0]['right']], 'next')['feedback'];
        $this->assertSame($this->questions[2]['id'], $feedback['targetQuestionId']);
        $this->answer(2, [], 'next');
        $this->answer(3, ['choice' => $this->questions[3]['right']], 'finish');

        $this->assertFinishedWith(2.0, 3.0);
        $this->assertSame(
            [$this->questions[0]['id'], $this->questions[2]['id'], $this->questions[3]['id']],
            $this->resultQuestionIds(),
        );
    }

    public function testAScenarioPathStoppedEarlyCountsTheRemainingQuestions(): void
    {
        $this->startAttempt(self::FEEDBACK_DIRECT, 4, scenario: true);

        // Only the first answer is given: the scenario still has a next question, so nothing was skipped after it
        $this->answer(0, ['choice' => $this->questions[0]['right']], 'next');

        $this->assertFinishedWith(1.0, 3.0);
    }

    public function testAnAnswerGivenOutOfTheScenarioOrderDoesNotShrinkTheTest(): void
    {
        $this->startAttempt(self::FEEDBACK_DIRECT, 4, scenario: true);

        $this->answer(3, ['choice' => $this->questions[3]['right']], 'finish');

        $this->assertFinishedWith(1.0, 4.0);
    }

    public function testAnAdaptiveAttemptStoppedEarlyCountsTheRemainingQuestions(): void
    {
        $this->startAttempt(self::FEEDBACK_PROGRESSIVE_ADAPTIVE, 3);

        $this->answer(0, ['choice' => $this->questions[0]['right']], 'next');

        $this->assertFinishedWith(1.0, 3.0);
    }

    public function testAnAdaptiveAttemptFollowsItsCategoryDestinations(): void
    {
        $this->startAttempt(self::FEEDBACK_PROGRESSIVE_ADAPTIVE, 3);
        $first = $this->addCategory(0, 'Level A');
        $second = $this->addCategory(1, 'Level B');
        $this->addCategory(2, 'Level C');
        // Level A leads to level B, which ends the test: level C is never offered
        $this->addDestination($first, '100:'.$second->getIid());

        $this->answer(0, ['choice' => $this->questions[0]['right']], 'next');
        $this->answer(1, ['choice' => $this->questions[1]['right']], 'finish');

        $this->assertFinishedWith(2.0, 2.0);
    }

    private function addCategory(int $index, string $title): CQuizQuestionCategory
    {
        $em = $this->getEntityManager();
        $course = $em->getRepository(Course::class)->find($this->course->getId());
        $category = (new CQuizQuestionCategory())
            ->setTitle($title)
            ->setDescription('')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        $em->getRepository(CQuizQuestionCategory::class)->create($category);
        $em->getRepository(CQuizQuestion::class)->find($this->questions[$index]['id'])->addCategory($category);
        $em->flush();

        return $category;
    }

    private function addDestination(CQuizQuestionCategory $category, string $destinations): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new CQuizRelQuestionCategory())
                ->setQuiz($em->getRepository(CQuiz::class)->find($this->quiz->getIid()))
                ->setCategory($em->getRepository(CQuizQuestionCategory::class)->find($category->getIid()))
                ->setCountQuestions(-1)
                ->setDestinations($destinations)
        );
        $em->flush();
    }

    public function testAnAnswerCannotBeReplacedOnceThePopupShowedItsResult(): void
    {
        $this->startAttempt(self::FEEDBACK_POPUP, 2);
        $wrong = (string) $this->questions[0]['wrong'];

        $first = $this->answer(0, ['choice' => $this->questions[0]['wrong']]);
        $this->assertFalse($first['answerLocked']);
        $this->assertSame('incorrect', $first['feedback']['status']);

        foreach ([['choice' => $this->questions[0]['right']], []] as $attempted) {
            $second = $this->answer(0, $attempted, 'next');
            // Not refused: the player saves again on "Next", and an error there would leave the learner stuck
            $this->assertTrue($second['success']);
            $this->assertTrue($second['answerLocked']);
            $this->assertSame([$wrong], array_column($second['savedAnswer'], 'answer'));
            $this->assertSame('incorrect', $second['feedback']['status']);
        }

        // The other questions stay open
        $this->assertFalse($this->answer(1, ['choice' => $this->questions[1]['right']], 'finish')['answerLocked']);

        $this->assertFinishedWith(1.0, 2.0);
    }

    public function testAQuestionLeftEmptyCanStillBeAnsweredAndRevealsNothing(): void
    {
        $this->startAttempt(self::FEEDBACK_POPUP, 1);

        $empty = $this->answer(0, [], 'next');
        $this->assertSame('empty', $empty['feedback']['status']);
        $this->assertSame([], $empty['feedback']['entries'], 'The comment of an answer would give the solution away.');

        $answered = $this->answer(0, ['choice' => $this->questions[0]['right']], 'finish');
        $this->assertFalse($answered['answerLocked']);
        $this->assertSame('correct', $answered['feedback']['status']);

        $this->assertFinishedWith(1.0, 1.0);
    }

    public function testAnEmptyAnswerRevealsNothingInTheDirectMode(): void
    {
        $this->startAttempt(self::FEEDBACK_DIRECT, 1);

        $this->assertSame([], $this->answer(0, [])['feedback']['entries']);
    }

    public function testAnAnswerCorrectedByATeacherStaysEditable(): void
    {
        $this->startAttempt(self::FEEDBACK_POPUP, 1, type: self::TYPE_FREE);

        $this->assertSame('pending', $this->answer(0, ['text' => 'First draft'])['feedback']['status']);
        $second = $this->answer(0, ['text' => 'Second draft']);

        $this->assertFalse($second['answerLocked']);
        $this->assertSame(['Second draft'], array_column($second['savedAnswer'], 'answer'));
    }

    public function testAnAnswerCannotBeReplacedOnceTheDirectModeShowedItsResult(): void
    {
        $this->startAttempt(self::FEEDBACK_DIRECT, 1);

        $this->assertSame('incorrect', $this->answer(0, ['choice' => $this->questions[0]['wrong']])['feedback']['status']);
        $second = $this->answer(0, ['choice' => $this->questions[0]['right']]);

        $this->assertTrue($second['answerLocked']);
        $this->assertSame('incorrect', $second['feedback']['status']);
        $this->assertFinishedWith(0.0, 1.0);
    }

    public function testTheAdaptiveModeLocksAnAnswerToo(): void
    {
        $this->startAttempt(self::FEEDBACK_PROGRESSIVE_ADAPTIVE, 1);

        $this->answer(0, ['choice' => $this->questions[0]['wrong']]);

        $this->assertTrue($this->answer(0, ['choice' => $this->questions[0]['right']])['answerLocked']);
        $this->assertFinishedWith(0.0, 1.0);
    }

    public function testAQuestionThatTheScenarioRepeatsCanBeAnsweredAgain(): void
    {
        // The scenario of the first question: repeat it until it is right, then jump to the third one
        $this->startAttempt(self::FEEDBACK_DIRECT, 3, scenario: true);

        $this->assertSame('repeat', $this->answer(0, ['choice' => $this->questions[0]['wrong']])['feedback']['afterAction']);
        $this->assertFalse($this->answer(0, ['choice' => $this->questions[0]['right']])['answerLocked']);
        // Once it is right, it is final
        $this->assertTrue($this->answer(0, ['choice' => $this->questions[0]['wrong']])['answerLocked']);
    }

    private function startAttempt(int $feedbackType, int $count, int $type = self::TYPE_UNIQUE, bool $scenario = false): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->course = $this->createCourse('Immediate feedback '.$suffix);
        $this->learner = $this->createUser('feedback_'.$suffix);
        $this->course->addUserAsStudent($this->learner);

        $this->quiz = (new CQuiz())
            ->setTitle('Immediate feedback '.$suffix)
            ->setFeedbackType($feedbackType)
            ->setMaxAttempt(0)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($this->quiz);

        $em = $this->getEntityManager();
        $relations = [];
        for ($position = 1; $position <= $count; ++$position) {
            $question = (new CQuizQuestion())
                ->setQuestion('Question '.$position)
                ->setType($type)
                ->setPonderation(1.0)
                ->setPosition($position)
                ->setLevel(1)
                ->setCreator($this->getAdmin())
                ->setParent($this->course)
                ->addCourseLink($this->course)
            ;
            self::getContainer()->get(CQuizQuestionRepository::class)->create($question);

            $right = $this->createAnswer($question, 1, true);
            $wrong = $this->createAnswer($question, 2, false);
            $relation = (new CQuizRelQuestion())
                ->setQuiz($this->quiz)
                ->setQuestion($question)
                ->setQuestionOrder($position)
            ;
            $em->persist($relation);
            $em->flush();

            $relations[] = $relation;
            $this->questions[] = [
                'id' => (int) $question->getIid(),
                'right' => (int) $right->getIid(),
                'wrong' => (int) $wrong->getIid(),
            ];
        }

        if ($scenario) {
            $relations[0]->setDestination((string) json_encode([
                'success' => ['type' => (string) $this->questions[2]['id'], 'url' => ''],
                'failure' => ['type' => 'repeat', 'url' => ''],
            ]));
        }
        $em->flush();

        $this->attemptId = (int) $this->send('POST', '/attempt', ['exerciseId' => (int) $this->quiz->getIid()])['attemptId'];
        $this->assertGreaterThan(0, $this->attemptId);
    }

    private function createAnswer(CQuizQuestion $question, int $position, bool $isRight): CQuizAnswer
    {
        $answer = (new CQuizAnswer())
            ->setQuestion($question)
            ->setAnswer($isRight ? 'Right' : 'Wrong')
            ->setComment('The right one is the first')
            ->setCorrect($isRight ? 1 : 0)
            ->setPonderation($isRight ? 1.0 : 0.0)
            ->setPosition($position)
        ;
        $this->getEntityManager()->persist($answer);

        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    private function answer(int $index, array $answer, string $navigationAction = 'none'): array
    {
        return $this->send('POST', '/attempt/'.$this->attemptId.'/answer', [
            'questionId' => $this->questions[$index]['id'],
            'answer' => $answer,
            'navigationAction' => $navigationAction,
        ]);
    }

    private function assertFinishedWith(float $score, float $maxScore): void
    {
        $finished = $this->send('POST', '/attempt/'.$this->attemptId.'/finish', ['confirmedSavedAnswers' => true]);

        $this->assertSame($score, (float) $finished['score']);
        $this->assertSame($maxScore, (float) $finished['maxScore']);
    }

    /**
     * @return array<int, int>
     */
    private function resultQuestionIds(): array
    {
        return array_map('intval', array_column($this->send('GET', '/attempt/'.$this->attemptId.'/result')['questions'], 'id'));
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $json = []): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($this->learner))->request(
            $method,
            '/api/exercise/runtime/'.$this->quiz->getIid().$path.'?cid='.$this->course->getId().'&sid=0&gid=0',
            'GET' === $method ? [] : ['json' => $json],
        );
        $this->assertResponseIsSuccessful();

        return $response->toArray();
    }
}
