<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The question editor writes the questions every exam is made of, so each question type must end up with the answers,
 * correctness flags and scores its marking later relies on, a malformed form must be refused before anything is
 * stored, and only the teachers of the course may use it.
 */
final class ExerciseQuestionEditorApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const UNIQUE = 1;
    private const MULTIPLE = 2;
    private const FREE = 5;
    private const MULTIPLE_COMBINATION = 9;
    private const UNIQUE_NO_OPTION = 10;
    private const TRUE_FALSE = 11;
    private const GLOBAL_MULTIPLE = 14;
    private const MULTIPLE_DROPDOWN = 29;
    private const PAGE_BREAK = 31;

    /**
     * @param array<string, mixed> $form
     * @param list<float>          $scores
     * @param list<int>            $correct
     */
    #[DataProvider('choiceQuestions')]
    public function testEachChoiceTypeStoresItsAnswersCorrectnessAndScore(array $form, float $weight, array $scores, array $correct): void
    {
        $f = $this->createContext('qed_choice');

        $response = $this->post($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor', $form + ['title' => 'A choice question']);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $question = $this->question((int) $response['data']['questionId']);
        $this->assertSame((int) $form['type'], $question->getType());
        $this->assertEquals($weight, $question->getPonderation());
        $stored = $this->answersOf($question);
        $this->assertSame(array_column($form['answers'], 'answer'), array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $stored));
        $this->assertEquals($scores, array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $stored));
        $this->assertSame($correct, array_map(static fn (CQuizAnswer $a): int => $a->getCorrect(), $stored));
        $this->assertCount(\count($stored), $response['data']['answers'], 'The saved question is returned for the form to display.');
        $this->assertSame(1, $this->relationCount($f['quiz'], $question), 'The new question joins the exercise.');
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: float, 2: list<float>, 3: list<int>}>
     */
    public static function choiceQuestions(): iterable
    {
        $answers = static fn (array ...$rows): array => array_map(static fn (array $row): array => ['answer' => $row[0], 'correct' => $row[1], 'score' => $row[2] ?? 0, 'comment' => $row[3] ?? ''], $rows);

        yield 'unique answer' => [['type' => self::UNIQUE, 'answers' => $answers(['Lima', true, 5, 'Well done'], ['Cusco', false], ['Iquitos', false])], 5.0, [5.0, 0.0, 0.0], [1, 0, 0]];

        yield 'multiple answer' => [['type' => self::MULTIPLE, 'answers' => $answers(['Two', true, 2], ['Three', true, 3], ['Four', false, -1])], 5.0, [2.0, 3.0, -1.0], [1, 1, 0]];

        yield 'multiple answer, all or nothing' => [['type' => self::MULTIPLE_COMBINATION, 'globalScore' => 8, 'answers' => $answers(['Two', true], ['Three', true], ['Four', false])], 8.0, [8.0, 0.0, 0.0], [1, 1, 0]];

        yield 'global multiple answer shares the score' => [['type' => self::GLOBAL_MULTIPLE, 'globalScore' => 6, 'answers' => $answers(['Two', true], ['Three', true], ['Four', false])], 6.0, [3.0, 3.0, -3.0], [1, 1, 0]];

        yield 'global multiple answer without negative marks' => [['type' => self::GLOBAL_MULTIPLE, 'globalScore' => 6, 'noNegativeScore' => true, 'answers' => $answers(['Two', true], ['Three', true], ['Four', false])], 6.0, [3.0, 3.0, 0.0], [1, 1, 0]];

        yield 'dropdown keeps the score of correct answers only' => [['type' => self::MULTIPLE_DROPDOWN, 'answers' => $answers(['Two', true, 4], ['Three', false, 9])], 4.0, [4.0, 0.0], [1, 0]];
    }

    public function testUniqueAnswerWithoutOptionGetsAFixedDontKnowAnswer(): void
    {
        $f = $this->createContext('qed_unknown');

        $response = $this->post($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor', [
            'type' => self::UNIQUE_NO_OPTION,
            'title' => 'Sure?',
            'answers' => [['answer' => 'Yes', 'correct' => true, 'score' => 3], ['answer' => 'No', 'correct' => false]],
        ]);

        $this->assertSame(201, $response['status']);
        $stored = $this->answersOf($this->question((int) $response['data']['questionId']));
        $this->assertCount(3, $stored);
        $last = $stored[2];
        $this->assertSame(666, $last->getPosition(), 'The "Don\'t know" answer is kept apart at its own position.');
        $this->assertSame(0, $last->getCorrect());
        $this->assertEquals(0, $last->getPonderation());
        $this->assertTrue(end($response['data']['answers'])['isUnknown']);
    }

    public function testTrueFalseStatementsKeepTheChosenAnswerAndScoreEachOne(): void
    {
        $f = $this->createContext('qed_tf');

        $response = $this->post($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor', [
            'type' => self::TRUE_FALSE,
            'title' => 'True or false',
            'correctScore' => 2,
            'wrongScore' => -1,
            'answers' => [
                ['answer' => 'The Earth is round', 'correctChoice' => 1],
                ['answer' => 'The Earth is flat', 'correctChoice' => 2],
                ['answer' => 'The Moon is cheese', 'correctChoice' => 2],
            ],
        ]);

        $this->assertSame(201, $response['status'], json_encode($response['data']));
        $question = $this->question((int) $response['data']['questionId']);
        $this->assertEquals(6, $question->getPonderation(), 'Each statement is worth the correct score.');
        $this->assertSame([1, 2, 2], array_column($response['data']['answers'], 'correctChoice'), 'The editor gets the chosen True/False back, not internal ids.');
        $opened = $this->get($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor/'.$question->getIid());
        $this->assertSame([1, 2, 2], array_column($opened['data']['answers'], 'correctChoice'), 'Opening the question later gives the same choices.');
        $this->assertSame([true, false, false], array_column($opened['data']['answers'], 'correct'));
        $this->assertCount(3, $this->answersOf($question));
    }

    public function testFreeAnswerAndPageBreakQuestionsNeedNoAnswers(): void
    {
        $f = $this->createContext('qed_free');
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';

        $free = $this->post($f['teacher'], $f['course'], $url, ['type' => self::FREE, 'title' => 'Explain', 'score' => 7]);
        $break = $this->post($f['teacher'], $f['course'], $url, ['type' => self::PAGE_BREAK, 'title' => 'Part two', 'score' => 9, 'mandatory' => true, 'duration' => 30]);

        $this->assertSame(201, $free['status']);
        $freeQuestion = $this->question((int) $free['data']['questionId']);
        $this->assertEquals(7, $freeQuestion->getPonderation());
        $this->assertCount(0, $this->answersOf($freeQuestion));
        $this->assertSame(201, $break['status']);
        $breakQuestion = $this->question((int) $break['data']['questionId']);
        $this->assertEquals(0, $breakQuestion->getPonderation(), 'A page break is never worth points.');
        $this->assertSame(0, (int) $breakQuestion->getMandatory());
        $this->assertNull($breakQuestion->getDuration());
        $this->assertSame([1, 2], array_map(static fn (CQuizRelQuestion $r): int => $r->getQuestionOrder(), $this->relations($f['quiz'])), 'Questions are appended in order.');
    }

    /**
     * @param array<string, mixed> $form
     */
    #[DataProvider('invalidForms')]
    public function testAMalformedFormIsRefusedAndNothingIsStored(array $form): void
    {
        $f = $this->createContext('qed_invalid');
        $before = $this->questionCount($f['quiz']);

        $response = $this->post($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor', $form);

        $this->assertSame(400, $response['status'], json_encode($response['data']));
        $this->assertSame($before, $this->questionCount($f['quiz']));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidForms(): iterable
    {
        $two = [['answer' => 'A', 'correct' => true, 'score' => 1], ['answer' => 'B', 'correct' => false]];

        yield 'no title' => [['type' => self::UNIQUE, 'title' => '  <p> </p> ', 'answers' => $two]];

        yield 'legacy-only type' => [['type' => 7, 'title' => 'Legacy', 'answers' => $two]];

        yield 'unknown type' => [['type' => 99, 'title' => 'Unknown', 'answers' => $two]];

        yield 'one answer only' => [['type' => self::UNIQUE, 'title' => 'One', 'answers' => [['answer' => 'A', 'correct' => true, 'score' => 1]]]];

        yield 'empty answers are ignored, leaving one' => [['type' => self::UNIQUE, 'title' => 'Blank', 'answers' => [['answer' => 'A', 'correct' => true, 'score' => 1], ['answer' => '<p></p>', 'correct' => false]]]];

        yield 'unique answer with two correct' => [['type' => self::UNIQUE, 'title' => 'Two right', 'answers' => [['answer' => 'A', 'correct' => true, 'score' => 1], ['answer' => 'B', 'correct' => true, 'score' => 1]]]];

        yield 'unique answer without a correct one' => [['type' => self::UNIQUE, 'title' => 'None right', 'answers' => [['answer' => 'A', 'correct' => false], ['answer' => 'B', 'correct' => false]]]];

        yield 'multiple answer without a correct one' => [['type' => self::MULTIPLE, 'title' => 'None right', 'answers' => [['answer' => 'A', 'correct' => false], ['answer' => 'B', 'correct' => false]]]];

        yield 'global score missing' => [['type' => self::GLOBAL_MULTIPLE, 'title' => 'No score', 'globalScore' => 0, 'answers' => $two]];

        yield 'true/false without a choice' => [['type' => self::TRUE_FALSE, 'title' => 'No choice', 'correctScore' => 1, 'answers' => [['answer' => 'A', 'correctChoice' => 1], ['answer' => 'B', 'correctChoice' => 0]]]];

        yield 'true/false without a score' => [['type' => self::TRUE_FALSE, 'title' => 'No score', 'correctScore' => 0, 'answers' => [['answer' => 'A', 'correctChoice' => 1], ['answer' => 'B', 'correctChoice' => 2]]]];

        yield 'free answer without a score' => [['type' => self::FREE, 'title' => 'No score', 'score' => 0]];

        yield 'dropdown without any score' => [['type' => self::MULTIPLE_DROPDOWN, 'title' => 'No score', 'answers' => [['answer' => 'A', 'correct' => true, 'score' => 0], ['answer' => 'B', 'correct' => false]]]];
    }

    public function testSavingAgainReplacesTheAnswersAndKeepsTheQuestionInPlace(): void
    {
        $f = $this->createContext('qed_update');
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';
        $first = $this->post($f['teacher'], $f['course'], $url, ['type' => self::UNIQUE, 'title' => 'First', 'answers' => [['answer' => 'A', 'correct' => true, 'score' => 4], ['answer' => 'B', 'correct' => false]]]);
        $second = $this->post($f['teacher'], $f['course'], $url, ['type' => self::UNIQUE, 'title' => 'Second', 'answers' => [['answer' => 'C', 'correct' => true, 'score' => 1], ['answer' => 'D', 'correct' => false]]]);
        $questionId = (int) $first['data']['questionId'];

        $updated = $this->post($f['teacher'], $f['course'], $url.'/'.$questionId, [
            'type' => self::MULTIPLE,
            'title' => 'First, edited',
            'difficulty' => 3,
            'feedback' => 'Read the lesson again',
            'answers' => [['answer' => 'X', 'correct' => true, 'score' => 2], ['answer' => 'Y', 'correct' => true, 'score' => 2], ['answer' => 'Z', 'correct' => false]],
        ]);

        $this->assertSame(201, $updated['status'], json_encode($updated['data']));
        $this->assertSame($questionId, (int) $updated['data']['questionId'], 'The same question is edited, not duplicated.');
        $question = $this->question($questionId);
        $this->assertSame('First, edited', $question->getQuestion());
        $this->assertSame(self::MULTIPLE, $question->getType());
        $this->assertSame(3, $question->getLevel());
        $this->assertEquals(4, $question->getPonderation());
        $this->assertSame(['X', 'Y', 'Z'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $this->answersOf($question)), 'The old answers are gone.');
        $this->assertSame([$questionId, (int) $second['data']['questionId']], array_map(static fn (CQuizRelQuestion $r): int => (int) $r->getQuestion()->getIid(), $this->relations($f['quiz'])), 'The question keeps its place in the exercise.');
        $opened = $this->get($f['teacher'], $f['course'], $url.'/'.$questionId);
        $this->assertSame(200, $opened['status']);
        $this->assertSame('First, edited', $opened['data']['title']);
        $this->assertSame(['X', 'Y', 'Z'], array_column($opened['data']['answers'], 'answer'));
        $this->assertSame(3, $opened['data']['difficulty']);
    }

    public function testTheCreateFormIsServedForEachSupportedTypeAndRefusedForAnUnknownOne(): void
    {
        $f = $this->createContext('qed_form');
        $base = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';

        $form = $this->get($f['teacher'], $f['course'], $base.'?type='.self::MULTIPLE);

        $this->assertSame(200, $form['status']);
        $this->assertSame(self::MULTIPLE, $form['data']['type']);
        $this->assertNotSame('', $form['data']['typeLabel']);
        $this->assertSame((int) $f['quiz']->getIid(), $form['data']['exerciseId']);
        $this->assertSame(200, $this->get($f['teacher'], $f['course'], $base.'?type='.self::FREE)['status']);
        $this->assertGreaterThanOrEqual(400, $this->get($f['teacher'], $f['course'], $base.'?type=99')['status']);
        $this->assertSame(404, $this->get($f['teacher'], $f['course'], $base.'/987654')['status'], 'An unknown question is not found.');
    }

    public function testAQuestionCanBeFiledInACategoryOfTheCourseButNotInAForeignOne(): void
    {
        $f = $this->createContext('qed_category');
        $own = $this->category($f['course'], 'Geography');
        $foreignCourse = $this->createCourse('Foreign categories');
        $foreign = $this->category($foreignCourse, 'Foreign category');
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';
        $form = ['type' => self::FREE, 'title' => 'Filed', 'score' => 2];

        $filed = $this->post($f['teacher'], $f['course'], $url, $form + ['categoryId' => (int) $own->getIid()]);
        $refused = $this->post($f['teacher'], $f['course'], $url, $form + ['categoryId' => (int) $foreign->getIid()]);

        $this->assertSame(201, $filed['status']);
        $this->assertSame((int) $own->getIid(), $filed['data']['categoryId']);
        $form = $this->get($f['teacher'], $f['course'], $url.'/'.$filed['data']['questionId']);
        $this->assertContains('Geography', array_column($form['data']['categoryOptions'], 'label'));
        $this->assertNotContains('Foreign category', array_column($form['data']['categoryOptions'], 'label'), 'Only the categories of the course are offered.');
        $this->assertSame((int) $own->getIid(), $form['data']['categoryId']);
        $this->assertGreaterThanOrEqual(400, $refused['status'], 'A category of another course must not be usable.');
        $this->assertNotSame((int) $foreign->getIid(), (int) ($refused['data']['categoryId'] ?? 0));
    }

    public function testOnlyTheTeachersOfTheCourseCanUseTheEditor(): void
    {
        $f = $this->createContext('qed_access');
        $outsider = $this->createUser('qed_access_outsider');
        $foreignCourse = $this->createCourse('Foreign editor course');
        $foreignTeacher = $this->createUser('qed_access_foreign', '', '', 'ROLE_TEACHER');
        $foreignCourse->addUserAsTeacher($foreignTeacher);
        $f['course']->setVisibility(Course::CLOSED);
        $courses = self::getContainer()->get(CourseRepository::class);
        $courses->update($f['course']);
        $courses->update($foreignCourse);
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';
        $form = ['type' => self::FREE, 'title' => 'Intruder', 'score' => 1];
        $before = $this->questionCount($f['quiz']);

        foreach ([$f['learner'], $outsider] as $user) {
            $this->assertSame(403, $this->post($user, $f['course'], $url, $form)['status']);
            $this->assertSame(403, $this->get($user, $f['course'], $url.'?type=5')['status']);
        }
        $this->assertSame(404, $this->post($foreignTeacher, $foreignCourse, $url, $form)['status'], 'A teacher cannot write into the exercise of another course.');
        $this->assertSame(404, $this->post($f['teacher'], $f['course'], '/api/exercise/questions/987654/editor', $form)['status']);

        $this->assertSame($before, $this->questionCount($f['quiz']));
    }

    public function testATeacherInStudentViewCannotSaveQuestions(): void
    {
        $f = $this->createContext('qed_student_view');
        self::getContainer()->get(SettingsManager::class)->updateSetting('course.student_view_enabled', 'true');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($f['teacher']));
        $query = '?cid='.$f['course']->getId().'&sid=0&gid=0';
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor'.$query;
        $options = ['json' => ['type' => self::FREE, 'title' => 'Saved in student view', 'score' => 1]];

        $client->request('GET', '/toggle_student_view'.$query)->getStatusCode();
        $this->assertSame(403, $client->request('POST', $url, $options)->getStatusCode(), 'In the student view the teacher cannot edit.');
        $this->assertSame(0, $this->questionCount($f['quiz']));
        $client->request('GET', '/toggle_student_view'.$query)->getStatusCode();
        $this->assertSame(201, $client->request('POST', $url, $options)->getStatusCode());
    }

    public function testAnExerciseInALearningPathIsReadOnlyUnlessThePlatformForcesEditing(): void
    {
        $f = $this->createContext('qed_lp');
        $lp = (new CLp())->setTitle('Path')->setParent($f['course'])->setCreator($f['teacher'])->setLpType(CLp::LP_TYPE)->setPreventReinit(false)->setMaxAttempts(0)->addCourseLink($f['course'], null, null, ResourceLink::VISIBILITY_PUBLISHED);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $items = self::getContainer()->get(CLpItemRepository::class);
        $root = $items->getRootItem((int) $lp->getIid());
        $items->create((new CLpItem())->setLp($lp)->setRoot($root)->setParent($root)->setTitle('Exam')->setItemType('quiz')->setPath((string) $f['quiz']->getIid())->setRef('')->setDisplayOrder(1)->setPrerequisite(''));
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';
        $form = ['type' => self::FREE, 'title' => 'Late addition', 'score' => 1];

        $this->assertSame(403, $this->post($f['teacher'], $f['course'], $url, $form)['status']);
        $opened = $this->get($f['teacher'], $f['course'], $url.'?type=5');
        $this->assertSame(200, $opened['status']);
        $this->assertTrue($opened['data']['isReadOnlyFromLearningPath']);
        $this->assertTrue($opened['data']['isLinkedToLearningPath']);
        $this->assertNotSame('', $opened['data']['learningPathReadOnlyMessage']);

        self::getContainer()->get(SettingsManager::class)->updateSetting('lp.force_edit_exercise_in_lp', 'true');
        $this->assertSame(201, $this->post($f['teacher'], $f['course'], $url, $form)['status'], 'The platform can allow editing an exercise that is in a learning path.');
    }

    public function testAnExerciseWithImmediateFeedbackOnlyAcceptsUniqueAnswerQuestions(): void
    {
        $f = $this->createContext('qed_adaptive');
        $f['quiz']->setFeedbackType(1);
        $this->getEntityManager()->flush();
        $url = '/api/exercise/questions/'.$f['quiz']->getIid().'/editor';
        $answers = [['answer' => 'A', 'correct' => true, 'score' => 1], ['answer' => 'B', 'correct' => false]];

        $this->assertSame(201, $this->post($f['teacher'], $f['course'], $url, ['type' => self::UNIQUE, 'title' => 'Allowed', 'answers' => $answers])['status']);
        $this->assertSame(400, $this->post($f['teacher'], $f['course'], $url, ['type' => self::MULTIPLE, 'title' => 'Refused', 'answers' => $answers])['status']);
        $this->assertSame(400, $this->post($f['teacher'], $f['course'], $url, ['type' => 8, 'title' => 'Delineation without the scenario setting'])['status']);
    }

    public function testTheGlobalQuestionBankHasItsOwnEditorThatLinksNothingToAnExercise(): void
    {
        $f = $this->createContext('qed_global');
        $url = '/api/exercise/questions/global/editor';
        $form = ['type' => self::UNIQUE, 'title' => 'Bank question', 'answers' => [['answer' => 'A', 'correct' => true, 'score' => 3], ['answer' => 'B', 'correct' => false]]];

        $created = $this->post($f['teacher'], $f['course'], $url, $form);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $questionId = (int) $created['data']['questionId'];
        $this->assertSame(0, $this->relationCountAny($questionId), 'A bank question is not part of any exercise yet.');
        $this->assertEquals(3, $this->question($questionId)->getPonderation());

        $updated = $this->post($f['teacher'], $f['course'], $url.'/'.$questionId, ['title' => 'Bank question, edited'] + $form);
        $this->assertSame(201, $updated['status']);
        $this->assertSame('Bank question, edited', $this->question($questionId)->getQuestion());
        $opened = $this->get($f['teacher'], $f['course'], $url.'/'.$questionId);
        $this->assertSame('Bank question, edited', $opened['data']['title']);
        $this->assertSame(200, $this->get($f['teacher'], $f['course'], $url.'?type=1')['status']);
        $this->assertSame(403, $this->post($f['learner'], $f['course'], $url, $form)['status']);
        $this->assertSame(404, $this->get($f['teacher'], $f['course'], $url.'/987654')['status']);
    }

    /**
     * @return array{course: Course, teacher: User, learner: User, quiz: CQuiz}
     */
    private function createContext(string $prefix): array
    {
        $course = $this->createCourse('Question editor '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $quiz = (new CQuiz())
            ->setTitle('Editor exercise '.$prefix)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->setMaxAttempt(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $this->getEntityManager()->getRepository(CQuiz::class)->create($quiz);

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner, 'quiz' => $quiz];
    }

    private function category(Course $course, string $title): CQuizQuestionCategory
    {
        $category = (new CQuizQuestionCategory())->setTitle($title)->setDescription('')->setCreator($this->getAdmin())->setParent($course)->addCourseLink($course);
        $this->getEntityManager()->getRepository(CQuizQuestionCategory::class)->create($category);

        return $category;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function post(User $user, Course $course, string $url, array $payload): array
    {
        return $this->send($user, $course, 'POST', $url, ['json' => $payload]);
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function get(User $user, Course $course, string $url): array
    {
        return $this->send($user, $course, 'GET', $url, []);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function send(User $user, Course $course, string $method, string $url, array $options): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request($method, $url.(str_contains($url, '?') ? '&' : '?').'cid='.$course->getId().'&sid=0&gid=0', $options);
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => $response->toArray(false)];
    }

    private function question(int $id): CQuizQuestion
    {
        $em = $this->getEntityManager();
        $em->clear();
        $question = $em->find(CQuizQuestion::class, $id);
        $this->assertNotNull($question);

        return $question;
    }

    /**
     * @return list<CQuizAnswer>
     */
    private function answersOf(CQuizQuestion $question): array
    {
        return $this->getEntityManager()->getRepository(CQuizAnswer::class)->findBy(['question' => $question], ['position' => 'ASC', 'iid' => 'ASC']);
    }

    /**
     * @return list<CQuizRelQuestion>
     */
    private function relations(CQuiz $quiz): array
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => (int) $quiz->getIid()], ['questionOrder' => 'ASC']);
    }

    private function questionCount(CQuiz $quiz): int
    {
        return \count($this->relations($quiz));
    }

    private function relationCount(CQuiz $quiz, CQuizQuestion $question): int
    {
        return \count(array_filter($this->relations($quiz), static fn (CQuizRelQuestion $r): bool => (int) $r->getQuestion()->getIid() === (int) $question->getIid()));
    }

    private function relationCountAny(int $questionId): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->createQuery('SELECT COUNT(r.iid) FROM '.CQuizRelQuestion::class.' r WHERE IDENTITY(r.question) = :q')->setParameter('q', $questionId)->getSingleScalarResult();
    }
}
