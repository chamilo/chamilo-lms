<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use MigrationMoodlePlugin;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The learning path and test (quiz) loaders of the MigrationMoodle plugin against the current Chamilo API.
 *
 * Those loaders used the learnpath constructor with a course code (it takes the CLp entity now), add_item() with
 * item ids as parents (it takes the parent CLpItem), learnpath::add_lp() as if it returned an id (it returns the
 * CLp), Exercise::updateTextWhenFinished() (now setTextWhenFinished()) and answers read back with a "destination"
 * column that no longer exists. The Moodle database is never touched: every loader receives the row the transformers
 * would have produced.
 */
final class MigrationMoodleLessonLoadersTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        $plugin = api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/';

        require_once $plugin.'Interfaces/LoaderInterface.php';
        foreach (glob($plugin.'Loader/*.php') as $file) {
            require_once $file;
        }
        foreach (glob($plugin.'Traits/*.php') as $file) {
            require_once $file;
        }

        require_once $plugin.'MigrationMoodlePlugin.php';

        require_once api_get_path(SYS_CODE_PATH).'lp/learnpath.class.php';

        require_once api_get_path(SYS_CODE_PATH).'exercise/exercise.class.php';

        $this->course = $this->createCourse('moodle-lessons');
        // What run_cli.php does before the tasks: the CLI has no PHP session and no logged in user.
        MigrationMoodlePlugin::create()->prepareCliContext();
    }

    public function testTheCliContextHasASessionAndTheAdminAsUser(): void
    {
        $this->assertSame(0, api_get_session_id());
        $this->assertSame(1, api_get_user_id());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function load(string $class, array $row): mixed
    {
        $class = 'Chamilo\PluginBundle\MigrationMoodle\Loader\\'.$class;

        return (new $class())->load($row);
    }

    private function newLp(string $title = 'section'): CLp
    {
        $lp = (new CLp())
            ->setLpType(1)
            ->setTitle($title)
            ->setCreator($this->getUser('admin'))
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return $lp;
    }

    /**
     * @return array<int, array<string, mixed>> the items of the learning path by title
     */
    private function itemsOf(int $lpId): array
    {
        $rows = $this->conn()->fetchAllAssociative(
            'SELECT i.iid, i.title, i.item_type, i.path, i.parent_item_id, i.display_order
             FROM c_lp_item i WHERE i.lp_id = ? ORDER BY i.display_order, i.iid',
            [$lpId]
        );

        $byTitle = [];
        foreach ($rows as $row) {
            $byTitle[$row['title']] = $row;
        }

        return $byTitle;
    }

    public function testCourseSectionLoaderCreatesTheLearningPathWithItsDescriptionDocument(): void
    {
        $lpId = $this->load('CourseSectionsLoader', [
            'course_code' => $this->course->getCode(),
            'name' => 'Section one',
            'description' => '<p>What this section is about</p>',
        ]);

        $this->assertIsInt($lpId);
        $this->assertSame('Section one', $this->conn()->fetchOne('SELECT title FROM c_lp WHERE iid = ?', [$lpId]));
        $items = $this->itemsOf($lpId);
        $this->assertArrayHasKey('Description', $items, 'The section description becomes the first document of the lp');
        $this->assertSame('document', $items['Description']['item_type']);
        $root = $items['root'];
        $this->assertSame((int) $root['iid'], (int) $items['Description']['parent_item_id']);
        $this->assertNotSame('0', (string) $items['Description']['path'], 'The item points to the created document');
    }

    public function testCourseSectionLoaderWithoutDescriptionAddsNoItem(): void
    {
        $lpId = $this->load('CourseSectionsLoader', [
            'course_code' => $this->course->getCode(),
            'name' => 'Empty section',
            'description' => '   ',
        ]);

        $this->assertSame(['root'], array_keys($this->itemsOf($lpId)));
    }

    #[DataProvider('moduleLoaders')]
    public function testModuleLoadersAddATopLevelItemOfTheirType(string $class, string $type): void
    {
        $lp = $this->newLp();

        $itemId = $this->load($class, [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'The module',
        ]);

        $items = $this->itemsOf($lp->getIid());
        $this->assertSame((int) $items['The module']['iid'], (int) $itemId);
        $this->assertSame($type, $items['The module']['item_type']);
        $this->assertSame(
            (int) $items['root']['iid'],
            (int) $items['The module']['parent_item_id'],
            'Top level items hang from the root item (SortSectionModuleLoader looks them up there)'
        );
    }

    public static function moduleLoaders(): array
    {
        return [
            'lesson' => ['CourseModulesLessonLoader', 'dir'],
            'quiz' => ['CourseModulesQuizLoader', 'quiz'],
            'url' => ['CourseModulesUrlLoader', 'link'],
        ];
    }

    public function testLessonPageLoaderAddsTheItemInsideTheLessonDirectoryAfterThePreviousPage(): void
    {
        $lp = $this->newLp();
        $dirId = $this->load('CourseModulesLessonLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'Lesson',
        ]);
        $firstId = $this->load('LessonPagesLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'parent' => $dirId,
            'previous' => 0,
            'item_type' => 'document',
            'title' => 'page 1',
        ]);
        $thirdId = $this->load('LessonPagesLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'parent' => $dirId,
            'previous' => $firstId,
            'item_type' => 'document',
            'title' => 'page 2',
        ]);

        $items = $this->itemsOf($lp->getIid());
        $this->assertSame($dirId, (int) $items['Lesson']['iid']);
        $this->assertSame($dirId, (int) $items['page 1']['parent_item_id']);
        $this->assertSame($dirId, (int) $items['page 2']['parent_item_id']);
        $this->assertSame((int) $thirdId, (int) $items['page 2']['iid']);
        $this->assertGreaterThan((int) $items['page 1']['display_order'], (int) $items['page 2']['display_order']);
    }

    public function testLessonPageDocumentLoaderCreatesTheHtmlDocumentAndPointsTheItemAtIt(): void
    {
        $lp = $this->newLp();
        $itemId = $this->load('CourseModulesLessonLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'Lesson',
        ]);

        $docId = $this->load('LessonPagesDocumentLoader', [
            'c_id' => $this->course->getId(),
            'lp_id' => $lp->getIid(),
            'item_id' => $itemId,
            'item_title' => 'Page content',
            'item_content' => '<p>Hello Moodle</p>',
        ]);

        $this->assertGreaterThan(0, (int) $docId);
        $this->assertSame((string) $docId, $this->conn()->fetchOne('SELECT path FROM c_lp_item WHERE iid = ?', [$itemId]));
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM c_document WHERE iid = ?', [$docId])
        );
    }

    private function quizRow(string $title = 'Moodle quiz'): array
    {
        return [
            'c_id' => $this->course->getId(),
            'item_id' => 0,
            'exerciseTitle' => $title,
            'exerciseDescription' => '<p>intro</p>',
            'randomAnswers' => 1,
            'exerciseAttempts' => 3,
            'start_time' => '2026-01-01 08:00:00',
            'end_time' => '2026-02-01 08:00:00',
            'enabletimercontroltotalminutes' => 15,
            'pass_percentage' => 60,
        ];
    }

    public function testQuizzesLoaderCreatesTheQuizAndPointsTheLpItemAtIt(): void
    {
        $lp = $this->newLp();
        $itemId = $this->load('CourseModulesQuizLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'Quiz item',
        ]);
        $row = $this->quizRow();
        $row['item_id'] = $itemId;

        $quizId = $this->load('QuizzesLoader', $row);

        $quiz = $this->conn()->fetchAssociative('SELECT * FROM c_quiz WHERE iid = ?', [$quizId]);
        $this->assertSame('Moodle quiz', $quiz['title']);
        $this->assertSame(3, (int) $quiz['max_attempt']);
        $this->assertSame(60, (int) $quiz['pass_percentage']);
        $this->assertSame('', (string) $quiz['text_when_finished'], 'The end-of-test text is emptied');
        $this->assertSame((string) $quizId, $this->conn()->fetchOne('SELECT path FROM c_lp_item WHERE iid = ?', [$itemId]));
    }

    public function testCQuizLoaderCreatesTheQuiz(): void
    {
        $quizId = $this->load('CQuizLoader', $this->quizRow('Plain quiz') + [
            'sumgrades' => 10,
            'grade' => 10,
        ]);

        $this->assertSame('Plain quiz', $this->conn()->fetchOne('SELECT title FROM c_quiz WHERE iid = ?', [$quizId]));
    }

    public function testLessonQuestionPageQuizLoaderCreatesAnInactiveQuizForTheLpItem(): void
    {
        $lp = $this->newLp();
        $itemId = $this->load('CourseModulesQuizLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'Quiz item',
        ]);

        $quizId = $this->load('LessonQuestionPagesQuizLoader', [
            'c_id' => $this->course->getId(),
            'item_id' => $itemId,
            'item_title' => 'Question page',
        ]);

        $this->assertSame('Question page', $this->conn()->fetchOne('SELECT title FROM c_quiz WHERE iid = ?', [$quizId]));
        $this->assertSame((string) $quizId, $this->conn()->fetchOne('SELECT path FROM c_lp_item WHERE iid = ?', [$itemId]));
    }

    /**
     * @return array{quiz: int, question: int}
     */
    private function quizWithQuestion(int $type): array
    {
        $lp = $this->newLp();
        $itemId = $this->load('CourseModulesQuizLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'Quiz item',
        ]);
        $quizId = (int) $this->load('LessonQuestionPagesQuizLoader', [
            'c_id' => $this->course->getId(),
            'item_id' => $itemId,
            'item_title' => 'Question page',
        ]);
        $questionId = (int) $this->load('LessonQuestionPagesQuestionLoader', [
            'c_id' => $this->course->getId(),
            'quiz_id' => $quizId,
            'question_title' => 'What is 2+2?',
            'question_type' => $type,
        ]);

        return ['quiz' => $quizId, 'question' => $questionId];
    }

    public function testLessonQuestionPageQuestionLoaderAddsTheQuestionToTheQuiz(): void
    {
        $ids = $this->quizWithQuestion(UNIQUE_ANSWER);

        $this->assertSame(
            'What is 2+2?',
            $this->conn()->fetchOne('SELECT question FROM c_quiz_question WHERE iid = ?', [$ids['question']])
        );
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne(
                'SELECT COUNT(*) FROM c_quiz_rel_question WHERE quiz_id = ? AND question_id = ?',
                [$ids['quiz'], $ids['question']]
            )
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function answersOf(int $questionId): array
    {
        return $this->conn()->fetchAllAssociative(
            'SELECT answer, correct, comment, ponderation, position FROM c_quiz_answer WHERE question_id = ? ORDER BY position',
            [$questionId]
        );
    }

    public function testTrueFalseAnswersAreAppendedKeepingThePositionsAndTheScoresOfTheEarlierOnes(): void
    {
        $ids = $this->quizWithQuestion(UNIQUE_ANSWER);
        $base = ['c_id' => $this->course->getId(), 'quiz_id' => $ids['quiz'], 'question_id' => $ids['question']];

        $this->load('LessonAnswersTrueFalseLoader', $base + ['answer' => 'Four', 'is_correct' => 1, 'score' => 2, 'feedback' => 'Yes']);
        $this->load('LessonAnswersTrueFalseLoader', $base + ['answer' => 'Five', 'is_correct' => 0, 'score' => 0, 'feedback' => 'No']);

        $answers = $this->answersOf($ids['question']);
        $this->assertSame(['Four', 'Five'], array_column($answers, 'answer'));
        $this->assertSame([1, 2], array_map('intval', array_column($answers, 'position')));
        $this->assertSame([1, 0], array_map('intval', array_column($answers, 'correct')));
        $this->assertSame(2.0, (float) $answers[0]['ponderation'], 'The first answer keeps its own score when the second is added');
        $this->assertSame(
            2.0,
            (float) $this->conn()->fetchOne('SELECT ponderation FROM c_quiz_question WHERE iid = ?', [$ids['question']])
        );
    }

    public function testMultipleChoiceAnswersUseTheTrueFalseLoaderBehaviour(): void
    {
        $ids = $this->quizWithQuestion(UNIQUE_ANSWER);
        $base = ['c_id' => $this->course->getId(), 'quiz_id' => $ids['quiz'], 'question_id' => $ids['question']];

        $this->load('LessonAnswersMultipleChoiceLoader', $base + ['answer' => 'A', 'is_correct' => 1, 'score' => 1, 'feedback' => '']);

        $this->assertSame(['A'], array_column($this->answersOf($ids['question']), 'answer'));
    }

    public function testMultipleAnswerLoaderAddsEachAnswerWithItsCorrectFlag(): void
    {
        $ids = $this->quizWithQuestion(MULTIPLE_ANSWER);
        $base = ['c_id' => $this->course->getId(), 'quiz_id' => $ids['quiz'], 'question_id' => $ids['question']];

        $this->load('LessonAnswersMultipleAnswerLoader', $base + ['answer' => 'A', 'is_correct' => 1, 'score' => 1, 'feedback' => 'ok']);
        $this->load('LessonAnswersMultipleAnswerLoader', $base + ['answer' => 'B', 'is_correct' => 1, 'score' => 1, 'feedback' => 'ok']);

        $answers = $this->answersOf($ids['question']);
        $this->assertSame(['A', 'B'], array_column($answers, 'answer'));
        $this->assertSame([1, 2], array_map('intval', array_column($answers, 'position')));
    }

    public function testMatchingLoaderAddsTheOptionThenItsMatchingAnswer(): void
    {
        $ids = $this->quizWithQuestion(MATCHING);
        $base = ['c_id' => $this->course->getId(), 'quiz_id' => $ids['quiz'], 'question_id' => $ids['question']];

        $this->load('LessonAnswersMatchingLoader', $base + ['answer' => 'Paris', 'feedback' => 'France', 'score' => 1]);
        $this->load('LessonAnswersMatchingLoader', $base + ['answer' => 'Rome', 'feedback' => 'Italy', 'score' => 1]);

        $answers = $this->answersOf($ids['question']);
        $this->assertSame(['France', 'Paris', 'Italy', 'Rome'], array_column($answers, 'answer'));
        $this->assertSame([1, 2, 3, 4], array_map('intval', array_column($answers, 'position')));
    }

    public function testEssayLoaderSetsTheWeightingOfTheQuestion(): void
    {
        $ids = $this->quizWithQuestion(FREE_ANSWER);

        $this->load('LessonAnswersEssayLoader', [
            'c_id' => $this->course->getId(),
            'quiz_id' => $ids['quiz'],
            'question_id' => $ids['question'],
            'score' => 5,
        ]);

        $this->assertSame(
            5.0,
            (float) $this->conn()->fetchOne('SELECT ponderation FROM c_quiz_question WHERE iid = ?', [$ids['question']])
        );
    }

    public function testShortAnswerLoaderWritesTheFillBlanksAnswer(): void
    {
        $ids = $this->quizWithQuestion(FILL_IN_BLANKS);

        $this->load('LessonAnswersShortAnswerLoader', [
            'c_id' => $this->course->getId(),
            'quiz_id' => $ids['quiz'],
            'question_id' => $ids['question'],
            'answers' => 'Paris|Lyon',
            'scores' => 2,
            'comment' => 'c',
            'nb' => 1,
        ]);

        $answers = $this->answersOf($ids['question']);
        $this->assertCount(1, $answers);
        $this->assertStringStartsWith('[Paris|Lyon]::2:', $answers[0]['answer']);
    }

    public function testGapSelectLoaderWritesTheFillBlanksAnswerAndTheScore(): void
    {
        $ids = $this->quizWithQuestion(FILL_IN_BLANKS);

        $this->load('QuestionGapselectLoader', [
            'c_id' => $this->course->getId(),
            'quiz_id' => $ids['quiz'],
            'question_id' => $ids['question'],
            'answer' => 'Roses are [red|blue]::1:200:0@',
            'score' => 1,
            'comment' => 'c',
        ]);

        $this->assertCount(1, $this->answersOf($ids['question']));
        $this->assertSame(
            1.0,
            (float) $this->conn()->fetchOne('SELECT ponderation FROM c_quiz_question WHERE iid = ?', [$ids['question']])
        );
    }
}
