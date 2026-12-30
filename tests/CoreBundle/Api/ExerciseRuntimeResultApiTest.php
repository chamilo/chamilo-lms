<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionOption;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The result page of a finished attempt is built from the rows the learner saved and from the answer key.
 * A teacher gets all of it; a learner gets only what the exercise settings let them see, and must never get
 * the attempt of somebody else.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, quiz: CQuiz}
 * @psalm-type Question = array{id: int, answers: list<int>, options: list<int>}
 */
final class ExerciseRuntimeResultApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use ExerciseQuestionEditorApiTestTrait;

    private const UNIQUE = 1;
    private const FILL_BLANKS = 3;
    private const MATCHING = 4;
    private const FREE = 5;
    private const HOTSPOT = 6;
    private const TRUE_FALSE = 11;
    private const MEDIA = 15;
    private const DRAGGABLE = 18;
    private const ANNOTATION = 20;
    private const DEGREE_OF_CERTAINTY = 22;
    private const DROPDOWN = 29;

    public function testTheTeacherSeesEveryKindOfAnswerNextToTheExpectedOne(): void
    {
        $f = $this->createContext('res_kinds');
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, 'Because it is'], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $trueFalse = $this->rtQuestion($f, self::TRUE_FALSE, [['The sky is blue', 'opt:0', 1.0, ''], ['Grass is red', 'opt:1', 1.0, '']], 'True or false', 2.0, ['True', 'False']);
        $certainty = $this->rtQuestion($f, self::DEGREE_OF_CERTAINTY, [['Water is wet', 'opt:0', 1.0, '']], 'How sure', 1.0, ['True', 'False', 'Sure', 'Unsure']);
        $blanks = $this->rtQuestion($f, self::FILL_BLANKS, [['The [sky] is [blue]::1,1:200,200:0@', 0, 2.0, 'Look up']], 'Fill', 2.0);
        $matching = $this->rtQuestion($f, self::MATCHING, [['Animal', 0, 0.0, ''], ['Plant', 0, 0.0, ''], ['Cat', 'ref:0', 1.0, 'Meow'], ['Rose', 'ref:1', 1.0, '']], 'Match', 2.0);
        $ordering = $this->rtQuestion($f, self::DRAGGABLE, [['1', 0, 0.0, ''], ['2', 0, 0.0, ''], ['First', 1, 1.0, ''], ['Second', 2, 1.0, '']], 'Order', 2.0);
        $dropdown = $this->rtQuestion($f, self::DROPDOWN, [['Yes', 1, 1.0, ''], ['No', 0, 0.0, 'Not quite']], 'Choose', 1.0);
        $hotspot = $this->rtQuestion($f, self::HOTSPOT, [['Zone', 0, 3.0, 'North', ['type' => 'square', 'coordinates' => '10;10|50|50']]], 'Click', 3.0);
        $free = $this->rtQuestion($f, self::FREE, [], 'Essay', 5.0);
        $annotation = $this->rtQuestion($f, self::ANNOTATION, [], 'Mark', 4.0);
        $media = $this->rtQuestion($f, self::MEDIA, [], 'Read this', 0.0);
        $unknown = $this->rtQuestion($f, 99, [], 'Mystery', 1.0);

        $attempt = $this->rtAttempt($f, [$choice, $trueFalse, $certainty, $blanks, $matching, $ordering, $dropdown, $hotspot, $free, $annotation, $media, $unknown], [
            [$choice, (string) $choice['answers'][1], 0, 0.0],
            [$trueFalse, $trueFalse['answers'][0].':'.$trueFalse['options'][0], 0, 2.0],
            [$certainty, $certainty['answers'][0].':'.$certainty['options'][1].':'.$certainty['options'][2], 0, 0.0],
            [$blanks, 'The [sky][sky][1] is [blue][red][0]::1,1:200,200:0@', 0, 1.0],
            [$matching, (string) $matching['answers'][0], $matching['answers'][2], 1.0],
            [$matching, (string) $matching['answers'][0], $matching['answers'][3], 0.0],
            [$ordering, '1', $ordering['answers'][3], 0.0],
            [$ordering, '2', $ordering['answers'][2], 0.0],
            [$dropdown, (string) $dropdown['answers'][1], 0, 0.0],
            [$hotspot, $hotspot['answers'][0].':12;14|5;6', 0, 3.0],
            [$free, 'My essay', 0, 2.5, 'Good effort'],
            [$annotation, 'P)(1;2)(3;4|P)(7;8|T)(Hello)(5;6', 0, 1.0],
            [$unknown, 'raw', 0, 0.0],
        ], 18.0);

        $result = $this->rtResult($f, $attempt, $f['teacher']);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['canManage']);

        /** @var list<array<string, mixed>> $questions */
        $questions = $result['data']['questions'];
        $this->assertCount(12, $questions);
        $this->assertSame(range(1, 12), array_column($questions, 'position'));

        $this->assertSame('Pick one', $questions[0]['title']);
        $this->assertEquals(0, $questions[0]['score']);
        $this->assertEquals(1, $questions[0]['maxScore']);
        $this->assertFalse($questions[0]['isCorrect']);
        $answer = $questions[0]['answer'];
        $this->assertSame('choice', $answer['kind']);
        $this->assertSame(['Right', 'Wrong'], array_column($answer['choices'], 'answer'));
        $this->assertSame([false, true], array_column($answer['choices'], 'selected'), 'The learner chose the wrong answer.');
        $this->assertSame([true, false], array_column($answer['choices'], 'correct'), 'The teacher sees which one was right.');
        $this->assertSame('Because it is', $answer['choices'][0]['comment']);

        $answer = $questions[1]['answer'];
        $this->assertSame('true_false', $answer['kind']);
        $this->assertSame([$trueFalse['options'][0], null], array_column($answer['choices'], 'selectedOptionId'));
        $this->assertSame(['True', ''], array_column($answer['choices'], 'selectedOptionLabel'));
        $this->assertSame([$trueFalse['options'][0], $trueFalse['options'][1]], array_column($answer['choices'], 'correctOptionId'));
        $this->assertSame(['True', 'False'], array_column($answer['choices'], 'correctOptionLabel'));

        $answer = $questions[2]['answer'];
        $this->assertTrue($answer['hasDegreeCertainty']);
        $this->assertSame($certainty['options'][1], $answer['choices'][0]['selectedOptionId']);
        $this->assertSame($certainty['options'][2], $answer['choices'][0]['selectedDegreeId']);
        $this->assertSame('Sure', $answer['choices'][0]['selectedDegreeLabel']);

        $answer = $questions[3]['answer'];
        $this->assertSame('fill_blanks', $answer['kind']);
        $this->assertSame(['sky', 'red'], array_column($answer['blanks'], 'studentAnswer'));
        $this->assertSame(['sky', 'blue'], array_column($answer['blanks'], 'correctAnswer'));
        $this->assertSame(['1', '0'], array_column($answer['blanks'], 'studentScore'));
        $this->assertSame('Look up', $answer['comment']);

        $answer = $questions[4]['answer'];
        $this->assertSame('matching', $answer['kind']);
        $this->assertSame(['Cat', 'Rose'], array_column($answer['prompts'], 'answer'));
        $this->assertSame([$matching['answers'][0], $matching['answers'][0]], array_column($answer['prompts'], 'selectedOptionId'));
        $this->assertSame([true, false], array_column($answer['prompts'], 'isCorrect'), 'Cat belongs with Animal, Rose does not.');
        $this->assertSame([$matching['answers'][0], $matching['answers'][1]], array_column($answer['prompts'], 'correctOptionId'));
        $this->assertSame(['Animal', 'Plant'], array_column($answer['prompts'], 'correctOptionAnswer'));
        $this->assertSame(['Animal', 'Plant'], array_column($answer['options'], 'answer'));

        $answer = $questions[5]['answer'];
        $this->assertSame('draggable', $answer['kind']);
        $this->assertSame(['Second', 'First'], array_column($answer['studentItems'], 'answer'), 'Listed in the order the learner chose.');
        $this->assertSame(['First', 'Second'], array_column($answer['expectedItems'], 'answer'), 'Listed in the expected order.');
        $this->assertSame([false, false], array_column($answer['studentItems'], 'isCorrect'));

        $answer = $questions[6]['answer'];
        $this->assertSame('dropdown', $answer['kind']);
        $this->assertSame($dropdown['answers'][1], $answer['selectedId']);
        $this->assertSame([true, false], array_column($answer['options'], 'correct'));
        $this->assertSame('Not quite', $answer['options'][1]['comment']);

        $answer = $questions[7]['answer'];
        $this->assertSame('hotspot', $answer['kind']);
        $this->assertEquals([12, 5], array_column($answer['studentPoints'], 'x'));
        $this->assertSame($hotspot['answers'][0], $answer['studentPoints'][0]['answerId']);
        $this->assertSame(['square'], array_column($answer['zones'], 'hotspotType'));
        $this->assertSame('10;10|50|50', $answer['zones'][0]['coordinates']);
        $this->assertFalse($answer['delineation']);

        $answer = $questions[8]['answer'];
        $this->assertSame('free_answer', $answer['kind']);
        $this->assertSame('My essay', $answer['studentAnswer']);
        $this->assertSame('Good effort', $answer['teacherComment']);
        $this->assertEquals(2.5, $answer['marks']);

        $answer = $questions[9]['answer'];
        $this->assertSame('annotation', $answer['kind']);
        $this->assertEquals([[['x' => 1, 'y' => 2], ['x' => 3, 'y' => 4]]], array_column($answer['paths'], 'points'));
        $this->assertEquals([['text' => 'Hello', 'x' => 5, 'y' => 6]], $answer['texts']);

        $this->assertSame('content', $questions[10]['answer']['kind'], 'A media question only displays its text.');
        $this->assertNull($questions[10]['score']);
        $this->assertSame('unsupported', $questions[11]['answer']['kind']);
    }

    public function testAnswersAreRevealedOnlyOnceTheLastAllowedAttemptIsDone(): void
    {
        $f = $this->createContext('res_last_attempt');
        $f['quiz']->setResultsDisabled(4)->setMaxAttempt(2);
        $this->getEntityManager()->flush();
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, 'Because it is'], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $first = $this->rtAttempt($f, [$choice], [[$choice, (string) $choice['answers'][1], 0, 0.0]], 0.0);

        $beforeLearner = $this->rtResult($f, $first, $f['learner']);
        $beforeTeacher = $this->rtResult($f, $first, $f['teacher']);

        $this->assertSame(200, $beforeLearner['status']);
        $this->assertFalse($beforeLearner['data']['visibility']['isLastAllowedAttempt']);
        $this->assertFalse($beforeLearner['data']['visibility']['showExpectedAnswers']);
        $this->assertArrayNotHasKey('correct', $beforeLearner['data']['questions'][0]['answer']['choices'][0], 'The learner still has an attempt left, so the key stays secret.');
        $this->assertArrayNotHasKey('comment', $beforeLearner['data']['questions'][0]['answer']['choices'][0]);
        $this->assertSame([false, true], array_column($beforeLearner['data']['questions'][0]['answer']['choices'], 'selected'), 'They still see what they chose.');
        $this->assertTrue($beforeTeacher['data']['questions'][0]['answer']['choices'][0]['correct'], 'The teacher always sees it.');

        $this->rtAttempt($f, [$choice], [[$choice, (string) $choice['answers'][0], 0, 1.0]], 1.0);
        $after = $this->rtResult($f, $first, $f['learner']);

        $this->assertTrue($after['data']['visibility']['isLastAllowedAttempt']);
        $this->assertTrue($after['data']['questions'][0]['answer']['choices'][0]['correct'], 'Once the last attempt is done the answers are revealed.');
        $this->assertSame('Because it is', $after['data']['questions'][0]['answer']['choices'][0]['comment']);
        $this->assertSame([], $after['data']['correctionHistory']);
    }

    /**
     * @param array<string, bool> $expected
     */
    #[DataProvider('resultSettings')]
    public function testTheExerciseSettingDecidesWhatALearnerSeesOfTheirResult(int $resultsDisabled, array $expected, int $questionCount): void
    {
        $f = $this->createContext('res_setting_'.$resultsDisabled);
        $f['quiz']->setResultsDisabled($resultsDisabled);
        $this->getEntityManager()->flush();
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $attempt = $this->rtAttempt($f, [$choice], [[$choice, (string) $choice['answers'][0], 0, 1.0]], 1.0);

        $result = $this->rtResult($f, $attempt, $f['learner']);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        foreach ($expected as $flag => $value) {
            $this->assertSame($value, $result['data']['visibility'][$flag], $flag);
        }
        $this->assertCount($questionCount, $result['data']['questions']);
        if (1 === $questionCount && ($expected['showOnlyCorrectAnswers'] ?? false)) {
            $this->assertSame(['Right'], array_column($result['data']['questions'][0]['answer']['choices'], 'answer'), 'Only the correct answers are listed.');
            $this->assertSame([false], array_column($result['data']['questions'][0]['answer']['choices'], 'selected'), 'The learner is not told which one they chose.');
        }
        if ($expected['showRanking'] ?? false) {
            $this->assertNotSame([], $result['data']['ranking'], 'The ranking is listed.');
        } else {
            $this->assertSame([], $result['data']['ranking']);
        }
    }

    /**
     * @return iterable<string, array{0: int, 1: array<string, bool>, 2: int}>
     */
    public static function resultSettings(): iterable
    {
        yield 'score and expected answers' => [0, ['showScore' => true, 'showQuestionDetails' => true, 'showExpectedAnswers' => true, 'showStudentAnswers' => true, 'showOnlyCorrectAnswers' => false], 1];

        yield 'no score and no answers' => [1, ['showScore' => false, 'showQuestionDetails' => false, 'showExpectedAnswers' => false], 0];

        yield 'the score only' => [2, ['showScore' => true, 'showQuestionDetails' => false, 'showExpectedAnswers' => false], 0];

        yield 'the score with the categories' => [3, ['showScore' => true, 'showQuestionDetails' => false], 0];

        yield 'only the correct answers' => [7, ['showScore' => true, 'showQuestionDetails' => true, 'showExpectedAnswers' => true, 'showStudentAnswers' => false, 'showOnlyCorrectAnswers' => true], 1];

        yield 'the ranking' => [6, ['showScore' => true, 'showQuestionDetails' => false, 'showRanking' => true], 0];

        yield 'score, answers and ranking' => [8, ['showScore' => true, 'showQuestionDetails' => true, 'showExpectedAnswers' => true, 'showRanking' => true], 1];

        yield 'the radar' => [9, ['showScore' => true, 'showQuestionDetails' => false, 'showRadar' => true], 0];
    }

    public function testThePageConfigurationOfTheExerciseCanHideTheExpectedAnswersAndTheScores(): void
    {
        $f = $this->createContext('res_page_config');
        $f['quiz']->setResultsDisabled(0)->setPageResultConfiguration(['hideExpectedAnswers' => 1, 'hideQuestionScore' => 'on', 'hideTotalScore' => true]);
        $this->getEntityManager()->flush();
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $attempt = $this->rtAttempt($f, [$choice], [[$choice, (string) $choice['answers'][0], 0, 1.0]], 1.0);

        $result = $this->rtResult($f, $attempt, $f['learner'])['data'];

        $this->assertFalse($result['visibility']['showExpectedAnswers']);
        $this->assertFalse($result['visibility']['showQuestionScore']);
        $this->assertFalse($result['visibility']['showTotalScore']);
        $this->assertTrue($result['visibility']['showScore'], 'The attempt score itself stays; only the total is hidden.');
        $this->assertNull($result['questions'][0]['score']);
        $this->assertArrayNotHasKey('correct', $result['questions'][0]['answer']['choices'][0]);
    }

    public function testTheAnswerKeyHiddenFromALearnerIsLeftOutOfEveryKindOfQuestion(): void
    {
        $f = $this->createContext('res_key');
        $f['quiz']->setResultsDisabled(0)->setFeedbackType(2)->setPageResultConfiguration(['hideExpectedAnswers' => 1]);
        $this->getEntityManager()->flush();
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, 'Because it is'], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $blanks = $this->rtQuestion($f, self::FILL_BLANKS, [['The [sky] is [blue]::1,1:200,200:0@', 0, 2.0, 'Look up']], 'Fill', 2.0);
        $matching = $this->rtQuestion($f, self::MATCHING, [['Animal', 0, 0.0, ''], ['Plant', 0, 0.0, ''], ['Cat', 'ref:0', 1.0, 'Meow']], 'Match', 1.0);
        $ordering = $this->rtQuestion($f, self::DRAGGABLE, [['1', 0, 0.0, ''], ['2', 0, 0.0, ''], ['First', 1, 1.0, ''], ['Second', 2, 1.0, '']], 'Order', 2.0);
        $dropdown = $this->rtQuestion($f, self::DROPDOWN, [['Yes', 1, 1.0, ''], ['No', 0, 0.0, 'Not quite']], 'Choose', 1.0);
        $hotspot = $this->rtQuestion($f, self::HOTSPOT, [['Zone', 0, 3.0, 'North', ['type' => 'square', 'coordinates' => '10;10|50|50']]], 'Click', 3.0);
        $free = $this->rtQuestion($f, self::FREE, [], 'Essay', 5.0);
        $questions = [$choice, $blanks, $matching, $ordering, $dropdown, $hotspot, $free];
        $attempt = $this->rtAttempt($f, $questions, [
            [$choice, (string) $choice['answers'][1], 0, 0.0],
            [$blanks, 'The [sky][sky][1] is [blue][red][0]::1,1:200,200:0@', 0, 1.0],
            [$matching, (string) $matching['answers'][1], $matching['answers'][2], 0.0],
            [$ordering, '1', $ordering['answers'][3], 0.0],
            [$dropdown, (string) $dropdown['answers'][1], 0, 0.0],
            [$hotspot, $hotspot['answers'][0].':12;14', 0, 3.0],
            [$free, 'My essay', 0, 2.5, 'Good effort'],
        ], 6.0);

        $learner = $this->rtResult($f, $attempt, $f['learner'])['data'];
        $teacher = $this->rtResult($f, $attempt, $f['teacher'])['data'];

        $this->assertFalse($learner['visibility']['showExpectedAnswers']);
        $this->assertFalse($learner['visibility']['showFeedback'], 'An exam never gives feedback.');
        [$learnerChoice, $learnerBlanks, $learnerMatching, $learnerOrdering, $learnerDropdown, $learnerHotspot, $learnerFree] = array_column($learner['questions'], 'answer');
        $this->assertSame([false, true], array_column($learnerChoice['choices'], 'selected'), 'They still see what they chose.');
        foreach ($learnerChoice['choices'] as $row) {
            $this->assertArrayNotHasKey('correct', $row);
            $this->assertArrayNotHasKey('comment', $row);
        }
        $this->assertSame('', $learnerBlanks['text'], 'The text with the right words in brackets is not sent.');
        $this->assertSame('', $learnerBlanks['comment']);
        $this->assertSame(['sky', 'red'], array_column($learnerBlanks['blanks'], 'studentAnswer'));
        foreach ($learnerBlanks['blanks'] as $blank) {
            $this->assertArrayNotHasKey('correctAnswer', $blank);
        }
        $this->assertSame('Plant', $learnerMatching['prompts'][0]['selectedOptionAnswer']);
        $this->assertArrayNotHasKey('correctOptionId', $learnerMatching['prompts'][0]);
        $this->assertArrayNotHasKey('correctOptionAnswer', $learnerMatching['prompts'][0]);
        $this->assertSame([], $learnerOrdering['expectedItems']);
        $this->assertSame(['Second'], array_column($learnerOrdering['studentItems'], 'answer'));
        $this->assertNull($learnerOrdering['studentItems'][0]['correctPosition'], 'The expected position of an item is not sent either.');
        $this->assertSame($dropdown['answers'][1], $learnerDropdown['selectedId']);
        foreach ($learnerDropdown['options'] as $option) {
            $this->assertArrayNotHasKey('correct', $option);
            $this->assertArrayNotHasKey('comment', $option);
        }
        $this->assertSame([], $learnerHotspot['zones'], 'The zones to hit are not sent.');
        $this->assertCount(1, $learnerHotspot['studentPoints']);
        $this->assertSame('My essay', $learnerFree['studentAnswer']);
        $this->assertNull($learnerFree['teacherComment'], 'The comment of the teacher is feedback, which an exam does not give.');

        [$teacherChoice, , , , , $teacherHotspot, $teacherFree] = array_column($teacher['questions'], 'answer');
        $this->assertTrue($teacherChoice['choices'][0]['correct']);
        $this->assertCount(1, $teacherHotspot['zones']);
        $this->assertSame('Good effort', $teacherFree['teacherComment'], 'The teacher always sees everything.');
    }

    public function testCorrectlyAnsweredQuestionsCanBeLeftOutOfTheResult(): void
    {
        $f = $this->createContext('res_hide_correct');
        $f['quiz']->setResultsDisabled(0)->setPageResultConfiguration(['hideCorrectAnsweredQuestions' => 1]);
        $this->getEntityManager()->flush();
        $right = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Got it', 1.0);
        $wrong = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Missed it', 1.0);
        $attempt = $this->rtAttempt($f, [$right, $wrong], [[$right, (string) $right['answers'][0], 0, 1.0], [$wrong, (string) $wrong['answers'][1], 0, 0.0]], 1.0);

        $learner = $this->rtResult($f, $attempt, $f['learner'])['data'];

        $this->assertSame(['Missed it'], array_column($learner['questions'], 'title'), 'The learner only sees what they missed.');
    }

    public function testOnlyTheOwnerOfAnAttemptOrATeacherCanReadItsResult(): void
    {
        $f = $this->createContext('res_owner');
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $attempt = $this->rtAttempt($f, [$choice], [[$choice, (string) $choice['answers'][0], 0, 1.0]], 1.0);
        $classmate = $this->createUser('res_owner_classmate');
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $course->addUserAsStudent($this->getEntityManager()->find(User::class, $classmate->getId()));
        self::getContainer()->get(CourseRepository::class)->update($course);

        $this->assertSame(200, $this->rtResult($f, $attempt, $f['learner'])['status']);
        $this->assertSame(404, $this->rtResult($f, $attempt, $classmate)['status'], 'A classmate cannot read it.');
        $this->assertSame(200, $this->rtResult($f, $attempt, $f['teacher'])['status']);
        $this->assertSame(404, $this->rtResult($f, 99999999, $f['teacher'])['status'], 'There is no such attempt.');
        $this->assertSame(404, $this->rtResult($f, $attempt, $f['teacher'], exerciseId: 99999999)['status'], 'There is no such exercise.');
    }

    public function testAnAttemptStillInProgressHasNoResultYet(): void
    {
        $f = $this->createContext('res_open');
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $attempt = $this->rtAttempt($f, [$choice], [], 0.0, 'incomplete');

        $this->assertSame(400, $this->rtResult($f, $attempt, $f['learner'])['status']);
        $this->assertSame(400, $this->rtResult($f, $attempt, $f['teacher'])['status']);
    }

    public function testAnExerciseOfAnotherCourseOrOneThatIsHiddenGivesNoResultToALearner(): void
    {
        $f = $this->createContext('res_scope');
        $other = $this->createContext('res_scope_other');
        $choice = $this->rtQuestion($f, self::UNIQUE, [['Right', 1, 1.0, ''], ['Wrong', 0, 0.0, '']], 'Pick one', 1.0);
        $attempt = $this->rtAttempt($f, [$choice], [[$choice, (string) $choice['answers'][0], 0, 1.0]], 1.0);

        $this->assertSame(403, $this->rtResult($f, $attempt, $f['learner'], exerciseId: (int) $other['quiz']->getIid())['status'], 'The exercise belongs to another course.');

        $quiz = $this->getEntityManager()->find(CQuiz::class, $f['quiz']->getIid());
        foreach ($quiz->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        }
        $this->getEntityManager()->flush();
        $this->assertSame(403, $this->rtResult($f, $attempt, $f['learner'])['status'], 'The exercise has been hidden since.');
        $this->assertSame(200, $this->rtResult($f, $attempt, $f['teacher'])['status'], 'A teacher still reads the results of a hidden exercise.');
    }

    /**
     * @param Context                                                                               $f
     * @param list<array{0: string, 1: int|string, 2: float, 3: string, 4?: array<string, string>}> $answers each as [text, correct ('opt:N' = Nth option, 'ref:N' = Nth answer), ponderation, comment, hotspot]
     * @param list<string>                                                                          $options
     *
     * @return Question
     */
    private function rtQuestion(array $f, int $type, array $answers, string $title, float $maxScore, array $options = []): array
    {
        $em = $this->getEntityManager();
        $position = 1 + (int) $em->getRepository(CQuizRelQuestion::class)->count(['quiz' => $f['quiz']->getIid()]);
        $question = (new CQuizQuestion())
            ->setQuestion($title)
            ->setType($type)
            ->setPonderation($maxScore)
            ->setPosition($position)
            ->setLevel(1)
            ->setCreator($this->getAdmin())
            ->setParent($f['course'])
            ->addCourseLink($f['course'])
        ;
        $em->getRepository(CQuizQuestion::class)->create($question);

        $optionIds = [];
        foreach ($options as $index => $label) {
            $option = (new CQuizQuestionOption())->setQuestion($question)->setTitle($label)->setPosition($index + 1);
            $em->persist($option);
            $em->flush();
            $optionIds[] = (int) $option->getIid();
        }

        $answerIds = [];
        foreach ($answers as $index => $row) {
            [$text, $correct, $ponderation, $comment] = $row;
            if (\is_string($correct) && str_starts_with($correct, 'opt:')) {
                $correct = $optionIds[(int) substr($correct, 4)];
            } elseif (\is_string($correct) && str_starts_with($correct, 'ref:')) {
                $correct = $answerIds[(int) substr($correct, 4)];
            }
            $answer = (new CQuizAnswer())
                ->setQuestion($question)
                ->setAnswer($text)
                ->setComment($comment)
                ->setCorrect((int) $correct)
                ->setPonderation($ponderation)
                ->setPosition($index + 1)
            ;
            if (isset($row[4])) {
                $answer->setHotspotType($row[4]['type'])->setHotspotCoordinates($row[4]['coordinates']);
            }
            $em->persist($answer);
            $em->flush();
            $answerIds[] = (int) $answer->getIid();
        }
        $em->persist((new CQuizRelQuestion())->setQuiz($f['quiz'])->setQuestion($question)->setQuestionOrder($position));
        $em->flush();

        return ['id' => (int) $question->getIid(), 'answers' => $answerIds, 'options' => $optionIds];
    }

    /**
     * A finished attempt of the learner, with the rows they saved: [question, answer, position, marks, teacher comment].
     *
     * @param Context                                                           $f
     * @param list<Question>                                                    $questions
     * @param list<array{0: Question, 1: string, 2: int, 3: float, 4?: string}> $rows
     */
    private function rtAttempt(array $f, array $questions, array $rows, float $score, string $status = ''): int
    {
        $em = $this->getEntityManager();
        $attempt = (new TrackEExercise())
            ->setUser($em->find(User::class, $f['learner']->getId()))
            ->setCourse($em->find(Course::class, $f['course']->getId()))
            ->setQuiz($em->find(CQuiz::class, $f['quiz']->getIid()))
            ->setStatus($status)
            ->setScore($score)
            ->setMaxScore(array_sum(array_map(static fn (array $q): float => 1.0, $questions)))
            ->setDataTracking(implode(',', array_column($questions, 'id')))
            ->setUserIp('127.0.0.1')
            ->setStartDate(new DateTime('-10 minutes'))
            ->setExeDate(new DateTime())
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        foreach ($rows as $index => $row) {
            [$question, $answer, $position, $marks] = $row;
            $em->persist(
                (new TrackEAttempt())
                    ->setTrackEExercise($attempt)
                    ->setUser($attempt->getUser())
                    ->setQuestionId($question['id'])
                    ->setAnswer($answer)
                    ->setPosition($position)
                    ->setMarks($marks)
                    ->setTeacherComment($row[4] ?? '')
                    ->setTms(new DateTime())
                    ->setSecondsSpent(5 + $index)
            );
        }
        $em->flush();

        return (int) $attempt->getExeId();
    }

    /**
     * @param Context $f
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function rtResult(array $f, int $attemptId, User $as, ?int $exerciseId = null): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($as))->request(
            'GET',
            '/api/exercise/runtime/'.($exerciseId ?? $f['quiz']->getIid()).'/attempt/'.$attemptId.'/result?cid='.$f['course']->getId().'&sid=0&gid=0',
        );

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }
}
