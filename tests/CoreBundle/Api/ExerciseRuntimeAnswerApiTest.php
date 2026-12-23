<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * While a learner takes an exercise, every Next click saves the answer of the current question as draft rows.
 * What is stored here is what the final marking reads, so each question type must keep exactly what was chosen,
 * and a learner must never be able to write into an attempt, a question or an exercise that is not theirs to answer.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, quiz: CQuiz}
 * @psalm-type RunningExercise = array{course: Course, teacher: User, learner: User, quiz: CQuiz, questions: list<array{id: int, answers: list<int>}>, attemptId: int, categories: list<int>}
 */
final class ExerciseRuntimeAnswerApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use ExerciseQuestionEditorApiTestTrait;

    private const UNIQUE = 1;
    private const MULTIPLE = 2;
    private const FILL_BLANKS = 3;
    private const MATCHING = 4;
    private const FREE = 5;
    private const HOTSPOT = 6;
    private const TRUE_FALSE = 11;
    private const DRAGGABLE = 18;
    private const ANNOTATION = 20;
    private const DEGREE_OF_CERTAINTY = 22;
    private const DROPDOWN_COMBINATION = 28;
    private const DROPDOWN = 29;

    /**
     * @param callable(list<int>): array<string, mixed>           $payload
     * @param callable(list<int>): list<array{0: string, 1: int}> $expected
     */
    #[DataProvider('draftAnswers')]
    public function testEachQuestionTypeStoresTheChosenAnswerAsDraftRows(int $type, callable $payload, callable $expected, array $corrects = [1, 0]): void
    {
        $f = $this->startExercise('ans_types', [['type' => $type, 'answers' => $this->answersWithCorrect($corrects)]]);
        $ids = $f['questions'][0]['answers'];

        $saved = $this->answer($f, ['questionId' => $f['questions'][0]['id'], 'answer' => $payload($ids), 'secondsSpent' => 12]);

        $this->assertSame(201, $saved['status'], json_encode($saved['data']));
        $this->assertTrue($saved['data']['success']);
        $this->assertSame('Draft answer saved', $saved['data']['message']);
        $this->assertSame($expected($ids), $this->rows($f['attemptId'], $f['questions'][0]['id']));
        $this->assertSame(array_fill(0, \count($expected($ids)), 12), $this->secondsSpent($f['attemptId'], $f['questions'][0]['id']), 'The time spent on the question is kept on every row.');
    }

    /**
     * @return iterable<string, array{0: int, 1: callable(list<int>): array<string, mixed>, 2: callable(list<int>): list<array{0: string, 1: int}>, 3?: list<int>}>
     */
    public static function draftAnswers(): iterable
    {
        yield 'a unique choice' => [
            self::UNIQUE,
            static fn (array $ids): array => ['choice' => $ids[0]],
            static fn (array $ids): array => [[(string) $ids[0], 0]],
        ];

        yield 'a unique choice sent as a plain value' => [
            self::UNIQUE,
            static fn (array $ids): array => ['value' => $ids[1]],
            static fn (array $ids): array => [[(string) $ids[1], 0]],
        ];

        yield 'several choices, without duplicates or junk' => [
            self::MULTIPLE,
            static fn (array $ids): array => ['choices' => [$ids[2], $ids[0], $ids[2], 0, -3, '']],
            static fn (array $ids): array => [[(string) $ids[2], 0], [(string) $ids[0], 1]],
            [1, 0, 0],
        ];

        yield 'true or false statements, ignoring the unanswered ones' => [
            self::TRUE_FALSE,
            static fn (array $ids): array => ['trueFalse' => [$ids[0] => 1, $ids[1] => 2, $ids[2] => 0, 'x' => 3]],
            static fn (array $ids): array => [[$ids[0].':1', 0], [$ids[1].':2', 1]],
            [1, 0, 0],
        ];

        yield 'true or false with the degree of certainty' => [
            self::DEGREE_OF_CERTAINTY,
            static fn (array $ids): array => ['trueFalse' => [$ids[0] => 1, $ids[1] => 2], 'degreeCertainty' => [$ids[0] => 3]],
            static fn (array $ids): array => [[$ids[0].':1:3', 0], [$ids[1].':2:0', 1]],
            [1, 0],
        ];

        yield 'a drop-down choice' => [
            self::DROPDOWN,
            static fn (array $ids): array => ['dropdown' => $ids[1]],
            static fn (array $ids): array => [[(string) $ids[1], 0]],
        ];

        yield 'several drop-down choices' => [
            self::DROPDOWN_COMBINATION,
            static fn (array $ids): array => ['choices' => [$ids[0], $ids[1]]],
            static fn (array $ids): array => [[(string) $ids[0], 0], [(string) $ids[1], 1]],
        ];

        yield 'a free answer' => [
            self::FREE,
            static fn (array $ids): array => ['text' => 'My <b>essay</b>'],
            static fn (array $ids): array => [['My <b>essay</b>', 0]],
        ];

        yield 'an ordering, ignoring duplicates, unknown items and numbered slots' => [
            self::DRAGGABLE,
            static fn (array $ids): array => ['order' => [$ids[3], $ids[2], $ids[3], $ids[0], 99999999]],
            static fn (array $ids): array => [['2', $ids[2]], ['1', $ids[3]]],
            [0, 0, 1, 2],
        ];

        yield 'a matching, ignoring unanswered prompts' => [
            self::MATCHING,
            static fn (array $ids): array => ['matching' => [$ids[2] => $ids[1], $ids[3] => $ids[0], 0 => $ids[0], $ids[4] => 0]],
            static fn (array $ids): array => [[(string) $ids[1], $ids[2]], [(string) $ids[0], $ids[3]]],
            [0, 0, 1, 2, 2],
        ];

        yield 'the points clicked on a hotspot' => [
            self::HOTSPOT,
            static fn (array $ids): array => ['points' => [['x' => 10.2, 'y' => 20, 'answerId' => 7], ['x' => 5, 'y' => 6], ['x' => 'a', 'y' => 1], ['y' => 3], ['x' => -4, 'y' => 2]]],
            static fn (array $ids): array => [['7:10;20|5;6|0;2', 0]],
        ];

        yield 'an annotation: strokes of two points or more, and clean texts' => [
            self::ANNOTATION,
            static fn (array $ids): array => [
                'paths' => [['points' => [['x' => 1.4, 'y' => 2.6], ['x' => '3', 'y' => 4]]], ['points' => [['x' => 1, 'y' => 1]]]],
                'texts' => [['text' => '<b>Hi</b>|there )( you', 'x' => 5, 'y' => 6], ['text' => '  ', 'x' => 1, 'y' => 1]],
            ],
            static fn (array $ids): array => [['P)(1;3)(3;4|T)(Hi there   you)(5;6', 0]],
        ];
    }

    public function testFillInTheBlanksKeepsTheCorrectAnswerNextToWhatTheLearnerTypedAndEscapesIt(): void
    {
        $f = $this->startExercise('ans_blanks', [['type' => self::FILL_BLANKS, 'answers' => [['answer' => 'The [sky] is [blue|red|green] and [sea]::1,1,1:200,200,200:0@', 'correct' => 0, 'ponderation' => 3.0]]]]);

        $saved = $this->answer($f, ['questionId' => $f['questions'][0]['id'], 'answer' => ['blanks' => [1 => '  sky ', 2 => ' red ', 3 => '<b>x</b>']]]);

        $this->assertSame(201, $saved['status'], json_encode($saved['data']));
        $this->assertSame(
            [['The [sky][sky][0] is [blue|red|green][ red ][0] and [sea][&lt;b&gt;x&lt;/b&gt;][0]::1,1,1:200,200,200:0@', 0]],
            $this->rows($f['attemptId'], $f['questions'][0]['id']),
            'Typed blanks are trimmed and escaped; the choice of a menu blank is kept as it was picked.',
        );
    }

    public function testFillInTheBlanksHonoursTheMarkerOfTheQuestion(): void
    {
        $f = $this->startExercise('ans_blanks_marker', [['type' => self::FILL_BLANKS, 'answers' => [['answer' => 'Pick {Mars} not [this]::1:200:1@', 'correct' => 0, 'ponderation' => 1.0]]]]);

        $this->answer($f, ['questionId' => $f['questions'][0]['id'], 'answer' => ['blanks' => [1 => 'Mars']]]);

        $this->assertSame([['Pick {Mars}{Mars}{0} not [this]::1:200:1@', 0]], $this->rows($f['attemptId'], $f['questions'][0]['id']));
    }

    public function testSavingAgainReplacesTheDraftAndAnEmptyAnswerClearsIt(): void
    {
        $f = $this->startExercise('ans_replace', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)], ['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        [$first, $second] = [$f['questions'][0]['id'], $f['questions'][1]['id']];

        $this->answer($f, ['questionId' => $second, 'answer' => ['text' => 'Kept']]);
        $this->answer($f, ['questionId' => $first, 'answer' => ['text' => 'One']]);
        $replaced = $this->answer($f, ['questionId' => $first, 'answer' => ['text' => 'Two']]);

        $this->assertSame('Draft answer saved', $replaced['data']['message']);
        $this->assertSame([['Two', 0]], $this->rows($f['attemptId'], $first), 'The new draft replaces the old one.');

        $cleared = $this->answer($f, ['questionId' => $first, 'answer' => ['text' => '']]);

        $this->assertSame('Draft answer cleared', $cleared['data']['message']);
        $this->assertSame([], $this->rows($f['attemptId'], $first));
        $this->assertSame([['Kept', 0]], $this->rows($f['attemptId'], $second), 'Other questions are left alone.');
    }

    public function testTheReviewListFollowsTheOrderOfTheExerciseAndCanBeChangedWithoutAnswering(): void
    {
        $f = $this->startExercise('ans_review', [['type' => self::UNIQUE, 'answers' => $this->plainAnswers(2)], ['type' => self::UNIQUE, 'answers' => $this->plainAnswers(2)], ['type' => self::UNIQUE, 'answers' => $this->plainAnswers(2)]]);
        [$q1, $q2, $q3] = array_column($f['questions'], 'id');

        $this->assertSame('Review list updated', $this->answer($f, ['questionId' => $q3, 'reviewLaterOnly' => true, 'reviewLater' => true])['data']['message']);
        $this->answer($f, ['questionId' => $q1, 'reviewLaterOnly' => true, 'reviewLater' => true]);
        $this->assertSame($q1.','.$q3, $this->attempt($f['attemptId'])->getQuestionsToCheck(), 'Questions are listed in the order of the exercise, not of the clicks.');

        $this->answer($f, ['questionId' => $q1, 'reviewLaterOnly' => true, 'reviewLater' => false]);
        $this->assertSame((string) $q3, $this->attempt($f['attemptId'])->getQuestionsToCheck());

        $this->answer($f, ['questionId' => $q1, 'reviewLaterOnly' => true]);
        $this->assertSame((string) $q3, $this->attempt($f['attemptId'])->getQuestionsToCheck(), 'Without a flag the list is left as it is.');
        $this->assertSame([], $this->rows($f['attemptId'], $q1), 'Flagging a question does not answer it.');

        $this->answer($f, ['questionId' => $q2, 'answer' => ['choice' => $f['questions'][1]['answers'][0]], 'reviewLater' => true]);
        $this->assertSame($q2.','.$q3, $this->attempt($f['attemptId'])->getQuestionsToCheck(), 'An answer can be saved and flagged at once.');
    }

    public function testLiveTrackingOnlyRecordsTheChangeAndOnlyForChoiceQuestions(): void
    {
        $f = $this->startExercise('ans_log', [['type' => self::UNIQUE, 'answers' => $this->plainAnswers(2)], ['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        [$choice, $free] = array_column($f['questions'], 'id');

        $logged = $this->answer($f, ['questionId' => $choice, 'logOnly' => true, 'answer' => ['choice' => $f['questions'][0]['answers'][0]]]);

        $this->assertSame(201, $logged['status'], json_encode($logged['data']));
        $this->assertSame('Answer change recorded', $logged['data']['message']);
        $this->assertSame([], $this->rows($f['attemptId'], $choice), 'A tracked change is not a saved answer.');
        $this->assertSame(400, $this->answer($f, ['questionId' => $free, 'logOnly' => true, 'answer' => ['text' => 'x']])['status'], 'Open answers cannot be tracked live.');
    }

    public function testInThePopupModeAnAnsweredQuestionIsLockedAndKeepsItsFirstAnswer(): void
    {
        $f = $this->startExercise('ans_locked', [['type' => self::UNIQUE, 'answers' => [['answer' => 'Right', 'correct' => 1, 'ponderation' => 1.0], ['answer' => 'Wrong', 'correct' => 0, 'ponderation' => 0.0]]]], 3);
        [$right, $wrong] = $f['questions'][0]['answers'];
        $question = $f['questions'][0]['id'];

        $first = $this->answer($f, ['questionId' => $question, 'answer' => ['choice' => $wrong]]);
        $second = $this->answer($f, ['questionId' => $question, 'answer' => ['choice' => $right]]);
        $tracked = $this->answer($f, ['questionId' => $question, 'logOnly' => true, 'answer' => ['choice' => $right]]);

        $this->assertFalse($first['data']['answerLocked']);
        $this->assertTrue($second['data']['answerLocked']);
        $this->assertSame('Answer already evaluated', $second['data']['message']);
        $this->assertSame([[(string) $wrong, 0]], $this->rows($f['attemptId'], $question), 'The second answer is refused, the first one stands.');
        $this->assertTrue($tracked['data']['answerLocked'], 'Tracking a change of a locked question is refused too.');
    }

    public function testAMalformedRequestIsRefusedAndStoresNothing(): void
    {
        $f = $this->startExercise('ans_malformed', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        $question = $f['questions'][0]['id'];

        $this->assertSame(400, $this->answer($f, ['questionId' => 0, 'answer' => ['text' => 'x']])['status']);
        $this->assertSame(400, $this->answer($f, ['answer' => ['text' => 'x']])['status']);
        $this->assertSame(400, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'x']], attemptId: 0)['status']);
        $this->assertSame([], $this->rows($f['attemptId'], $question));
    }

    public function testAQuestionOfAnotherExerciseOrOutsideTheAttemptCannotBeAnswered(): void
    {
        $f = $this->startExercise('ans_foreign_question', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)], ['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        [$inAttempt, $notInAttempt] = array_column($f['questions'], 'id');
        $other = $this->startExercise('ans_other_exercise', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);

        $this->assertSame(404, $this->answer($f, ['questionId' => $other['questions'][0]['id'], 'answer' => ['text' => 'x']])['status'], 'A question that is not in this exercise.');
        $this->assertSame([], $this->rows($f['attemptId'], $other['questions'][0]['id']));

        $this->attempt($f['attemptId'])->setDataTracking((string) $inAttempt);
        $this->getEntityManager()->flush();
        $this->assertSame(403, $this->answer($f, ['questionId' => $notInAttempt, 'answer' => ['text' => 'x']])['status'], 'A question of the exercise that the attempt did not draw.');
        $this->assertSame([], $this->rows($f['attemptId'], $notInAttempt));
        $this->assertSame(201, $this->answer($f, ['questionId' => $inAttempt, 'answer' => ['text' => 'x']])['status']);
    }

    public function testOnlyTheLearnerWhoOwnsAnOpenAttemptCanAnswerIt(): void
    {
        $f = $this->startExercise('ans_owner', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        $question = $f['questions'][0]['id'];
        $classmate = $this->createUser('ans_owner_classmate');
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $course->addUserAsStudent($this->getEntityManager()->find(User::class, $classmate->getId()));
        self::getContainer()->get(CourseRepository::class)->update($course);
        $outsider = $this->createUser('ans_owner_outsider');

        $this->assertSame(404, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'stolen']], as: $classmate)['status'], 'A classmate cannot write into the attempt.');
        $this->assertSame(404, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'stolen']], as: $outsider)['status'], 'On a course open to the platform anyone passes the role check, but the attempt is not theirs.');

        $this->attempt($f['attemptId'])->setStatus('');
        $this->getEntityManager()->flush();
        $this->assertSame(404, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'late']])['status'], 'A finished attempt is closed.');
        $this->assertSame([], $this->rows($f['attemptId'], $question));

        $closed = $this->getEntityManager()->find(Course::class, $f['course']->getId())->setVisibility(Course::CLOSED);
        self::getContainer()->get(CourseRepository::class)->update($closed);
        $this->assertSame(403, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'stolen']], as: $outsider)['status'], 'On a closed course someone outside it is refused outright.');
        $this->assertSame([], $this->rows($f['attemptId'], $question));
    }

    public function testAnExpiredAttemptRefusesNewAnswers(): void
    {
        $f = $this->startExercise('ans_expired', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        $question = $f['questions'][0]['id'];

        $this->attempt($f['attemptId'])->setExpiredTimeControl(new DateTime('-1 minute'));
        $this->getEntityManager()->flush();
        $this->assertSame(403, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'too late']])['status']);
        $this->assertSame([], $this->rows($f['attemptId'], $question));

        $this->attempt($f['attemptId'])->setExpiredTimeControl(new DateTime('+1 hour'));
        $this->getEntityManager()->flush();
        $this->assertSame(201, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'in time']])['status']);
    }

    public function testAnExerciseThatIsHiddenClosedOrNotOpenYetCannotBeAnswered(): void
    {
        $f = $this->startExercise('ans_availability', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        $question = $f['questions'][0]['id'];
        $answer = fn (): int => $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'x']])['status'];
        $quiz = fn (): CQuiz => $this->getEntityManager()->find(CQuiz::class, $f['quiz']->getIid());

        $quiz()->setEndTime(new DateTime('-1 hour'));
        $this->getEntityManager()->flush();
        $this->assertSame(403, $answer(), 'The exercise is closed.');

        $quiz()->setEndTime(null)->setStartTime(new DateTime('+1 hour'));
        $this->getEntityManager()->flush();
        $this->assertSame(403, $answer(), 'The exercise is not open yet.');

        $quiz()->setStartTime(null);
        foreach ($quiz()->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        }
        $this->getEntityManager()->flush();
        $this->assertSame(403, $answer(), 'The exercise is hidden.');

        foreach ($quiz()->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_PUBLISHED);
        }
        $this->getEntityManager()->flush();
        $this->assertSame(201, $answer());
        $this->assertSame([['x', 0]], $this->rows($f['attemptId'], $question));
    }

    public function testAnExerciseOfAnotherCourseOrThatDoesNotExistCannotBeAnswered(): void
    {
        $f = $this->startExercise('ans_course_a', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        $other = $this->startExercise('ans_course_b', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)]]);
        $question = $f['questions'][0]['id'];

        $this->assertSame(403, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'x']], exerciseId: (int) $other['quiz']->getIid())['status'], 'The exercise belongs to another course.');
        $this->assertSame(404, $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'x']], exerciseId: 99999999)['status']);
        $this->assertSame([], $this->rows($f['attemptId'], $question));
    }

    public function testWhenBackwardsNavigationIsPreventedAnAnsweredStepCannotBeChangedAgain(): void
    {
        $f = $this->startExercise('ans_backwards', [['type' => self::FREE, 'answers' => $this->plainAnswers(1)], ['type' => self::FREE, 'answers' => $this->plainAnswers(1)], ['type' => self::FREE, 'answers' => $this->plainAnswers(1)]], 0, static function (CQuiz $quiz): void {
            $quiz->setPreventBackwards(1);
        });
        [$q1, $q2, $q3] = array_column($f['questions'], 'id');

        $this->assertSame(201, $this->answer($f, ['questionId' => $q1, 'answer' => ['text' => 'one'], 'navigationAction' => 'none'])['status']);
        $this->assertSame(0, $this->attempt($f['attemptId'])->getStepsCounter(), 'Saving without moving on does not lock the step.');

        $this->answer($f, ['questionId' => $q1, 'answer' => ['text' => 'one'], 'navigationAction' => 'next']);
        $this->assertSame(1, $this->attempt($f['attemptId'])->getStepsCounter());
        $this->assertSame(403, $this->answer($f, ['questionId' => $q1, 'answer' => ['text' => 'changed'], 'navigationAction' => 'none'])['status'], 'The first step is locked once the learner moved on.');
        $this->assertSame([['one', 0]], $this->rows($f['attemptId'], $q1));

        $this->assertSame(201, $this->answer($f, ['questionId' => $q2, 'answer' => ['text' => 'two'], 'navigationAction' => 'none'])['status']);
        $this->assertSame(1, $this->attempt($f['attemptId'])->getStepsCounter());
        $this->answer($f, ['questionId' => $q3, 'answer' => ['text' => 'three'], 'navigationAction' => 'finish']);
        $this->assertSame(3, $this->attempt($f['attemptId'])->getStepsCounter(), 'Finishing locks the last step too.');
    }

    public function testBlockedCategoriesAskForAConfirmationAfterTheirLastQuestion(): void
    {
        $f = $this->startCategorizedExercise('ans_blocking');
        [$a1, $a2, $b1] = array_column($f['questions'], 'id');
        $categoryA = $f['categories'][0];
        $answer = fn (int $question, string $navigation, bool $confirm = false): array => $this->answer($f, ['questionId' => $question, 'answer' => ['text' => 'x'], 'navigationAction' => $navigation, 'confirmCategory' => $confirm]);

        $this->assertSame('Draft answer saved', $answer($a1, 'next')['data']['message'], 'Not the last question of its category.');
        $this->assertSame('Draft answer saved', $answer($a2, 'none')['data']['message'], 'Without moving on there is nothing to confirm.');

        $reminder = $answer($a2, 'next');
        $this->assertSame('Category review required', $reminder['data']['message']);
        $this->assertSame(
            ['enabled' => true, 'categoryId' => $categoryA, 'categoryTitle' => 'Alpha', 'categoryDescription' => '', 'questionIds' => [$a1, $a2], 'afterAction' => 'next', 'lastCategory' => false],
            $reminder['data']['categoryReminder'],
        );
        $this->assertSame([['x', 0]], $this->rows($f['attemptId'], $a2), 'The answer is saved while the reminder is shown.');
        $this->assertSame('', (string) $this->attempt($f['attemptId'])->getBlockedCategories());

        $confirmed = $answer($a2, 'next', true);
        $this->assertSame('Draft answer saved', $confirmed['data']['message']);
        $this->assertSame((string) $categoryA, $this->attempt($f['attemptId'])->getBlockedCategories(), 'The confirmed category is blocked from now on.');
        $this->assertSame('Draft answer saved', $answer($a2, 'next')['data']['message'], 'A blocked category does not ask again.');

        $last = $answer($b1, 'finish');
        $this->assertSame('Category review required', $last['data']['message']);
        $this->assertTrue($last['data']['categoryReminder']['lastCategory'], 'The last category is flagged so the learner knows this ends the exercise.');
        $this->assertSame('finish', $last['data']['categoryReminder']['afterAction']);
    }

    public function testCategoriesAreOnlyBlockedWhenThePlatformAndTheExerciseBothAskForIt(): void
    {
        $f = $this->startCategorizedExercise('ans_no_blocking');
        $lastOfA = $f['questions'][1]['id'];
        $reminded = fn (): string => $this->answer($f, ['questionId' => $lastOfA, 'answer' => ['text' => 'x'], 'navigationAction' => 'next'])['data']['message'];

        $this->assertSame('Category review required', $reminded());

        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.block_category_questions', 'false');
        $this->assertSame('Draft answer saved', $reminded(), 'The platform setting is off.');

        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.block_category_questions', 'true');
        $this->blockCategoryField((int) $f['quiz']->getIid(), '0');
        $this->assertSame('Draft answer saved', $reminded(), 'The exercise does not ask for it.');
    }

    /**
     * @param list<array{type: int, answers: list<array<string, mixed>>, category?: int}> $specs
     * @param (callable(CQuiz): void)|null                                                $configure
     *
     * @return RunningExercise
     */
    private function startExercise(string $prefix, array $specs, int $feedbackType = 0, ?callable $configure = null): array
    {
        return $this->buildExercise($this->createContext($prefix), $specs, $feedbackType, $configure);
    }

    /**
     * Two questions in the category Alpha, then one in Beta, in an exercise that asks to block its categories.
     *
     * @return RunningExercise
     */
    private function startCategorizedExercise(string $prefix): array
    {
        $context = $this->createContext($prefix);
        $alpha = (int) $this->category($context['course'], 'Alpha')->getIid();
        $beta = (int) $this->category($context['course'], 'Beta')->getIid();
        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.block_category_questions', 'true');

        $free = ['type' => self::FREE, 'answers' => $this->plainAnswers(1)];
        $f = $this->buildExercise($context, [$free + ['category' => $alpha], $free + ['category' => $alpha], $free + ['category' => $beta]]);
        $f['categories'] = [$alpha, $beta];
        $this->blockCategoryField((int) $f['quiz']->getIid(), '1');

        return $f;
    }

    /**
     * Adds the questions to the exercise of the context, then lets its learner start an attempt the way the player does.
     *
     * @param Context                                                                     $f
     * @param list<array{type: int, answers: list<array<string, mixed>>, category?: int}> $specs
     * @param (callable(CQuiz): void)|null                                                $configure
     *
     * @return RunningExercise
     */
    private function buildExercise(array $f, array $specs, int $feedbackType = 0, ?callable $configure = null): array
    {
        $em = $this->getEntityManager();
        $f['quiz']->setFeedbackType($feedbackType)->setRandom(0);
        if (null !== $configure) {
            $configure($f['quiz']);
        }
        $em->flush();

        $questions = [];
        foreach ($specs as $index => $spec) {
            $question = (new CQuizQuestion())
                ->setQuestion('Question '.($index + 1))
                ->setType($spec['type'])
                ->setPonderation(1.0)
                ->setPosition($index + 1)
                ->setLevel(1)
                ->setCreator($this->getAdmin())
                ->setParent($f['course'])
                ->addCourseLink($f['course'])
            ;
            $em->getRepository(CQuizQuestion::class)->create($question);
            if (isset($spec['category'])) {
                $question->addCategory($em->find(CQuizQuestionCategory::class, $spec['category']));
            }
            $answerIds = [];
            foreach ($spec['answers'] as $position => $row) {
                $answer = (new CQuizAnswer())
                    ->setQuestion($question)
                    ->setAnswer((string) $row['answer'])
                    ->setComment('')
                    ->setCorrect((int) ($row['correct'] ?? 0))
                    ->setPonderation((float) ($row['ponderation'] ?? 0.0))
                    ->setPosition($position + 1)
                ;
                $em->persist($answer);
                $em->flush();
                $answerIds[] = (int) $answer->getIid();
            }
            $em->persist((new CQuizRelQuestion())->setQuiz($f['quiz'])->setQuestion($question)->setQuestionOrder($index + 1));
            $em->flush();
            $questions[] = ['id' => (int) $question->getIid(), 'answers' => $answerIds];
        }

        $started = $this->createClientWithCredentials($this->getUserTokenFromUser($f['learner']))->request(
            'POST',
            '/api/exercise/runtime/'.$f['quiz']->getIid().'/attempt?cid='.$f['course']->getId().'&sid=0&gid=0',
            ['json' => ['exerciseId' => (int) $f['quiz']->getIid()]],
        );
        $this->assertSame(201, $started->getStatusCode(), $started->getContent(false));
        $attemptId = (int) $started->toArray()['attemptId'];
        $this->assertGreaterThan(0, $attemptId);

        return $f + ['questions' => $questions, 'attemptId' => $attemptId, 'categories' => []];
    }

    private function blockCategoryField(int $quizId, string $value): void
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['variable' => 'block_category', 'itemType' => ExtraField::EXERCISE_FIELD_TYPE]);
        $this->assertNotNull($field, 'The block_category extra field of exercises is installed.');
        $row = $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $field, 'itemId' => $quizId]) ?? (new ExtraFieldValues())->setField($field)->setItemId($quizId);
        $em->persist($row->setFieldValue($value));
        $em->flush();
    }

    /**
     * @param list<int> $corrects The `correct` value of each answer, in order
     *
     * @return list<array{answer: string, correct: int, ponderation: float}>
     */
    private function answersWithCorrect(array $corrects): array
    {
        $answers = [];
        foreach ($corrects as $index => $correct) {
            $answers[] = ['answer' => 'Answer '.($index + 1), 'correct' => $correct, 'ponderation' => $correct > 0 ? 1.0 : 0.0];
        }

        return $answers;
    }

    /**
     * @return list<array{answer: string, correct: int, ponderation: float}>
     */
    private function plainAnswers(int $count): array
    {
        $answers = [];
        for ($position = 1; $position <= $count; ++$position) {
            $answers[] = ['answer' => 'Answer '.$position, 'correct' => 1 === $position ? 1 : 0, 'ponderation' => 1 === $position ? 1.0 : 0.0];
        }

        return $answers;
    }

    /**
     * @param array<string, mixed> $body
     * @param RunningExercise      $f
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function answer(array $f, array $body, ?User $as = null, ?int $attemptId = null, ?int $exerciseId = null): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($as ?? $f['learner']));
        $response = $client->request(
            'POST',
            '/api/exercise/runtime/'.($exerciseId ?? $f['quiz']->getIid()).'/attempt/'.($attemptId ?? $f['attemptId']).'/answer?cid='.$f['course']->getId().'&sid=0&gid=0',
            ['json' => $body],
        );

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }

    /**
     * @return list<array{0: string, 1: int}>
     */
    private function rows(int $attemptId, int $questionId): array
    {
        return array_map(
            static fn (TrackEAttempt $row): array => [(string) $row->getAnswer(), (int) $row->getPosition()],
            $this->attemptRows($attemptId, $questionId),
        );
    }

    /**
     * @return list<int>
     */
    private function secondsSpent(int $attemptId, int $questionId): array
    {
        return array_map(static fn (TrackEAttempt $row): int => (int) $row->getSecondsSpent(), $this->attemptRows($attemptId, $questionId));
    }

    /**
     * @return list<TrackEAttempt>
     */
    private function attemptRows(int $attemptId, int $questionId): array
    {
        $em = $this->getEntityManager();
        $em->clear();

        return array_values($em->getRepository(TrackEAttempt::class)->findBy(['trackExercise' => $attemptId, 'questionId' => $questionId], ['position' => 'ASC']));
    }

    private function attempt(int $attemptId): TrackEExercise
    {
        $em = $this->getEntityManager();
        $em->clear();
        $attempt = $em->find(TrackEExercise::class, $attemptId);
        $this->assertNotNull($attempt);

        return $attempt;
    }
}
