<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Exercise;
use ExerciseLib;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The learner sends the attempt id that Exercise::saveExerciseInLp() copies into the learning path, so only the last
 * finished attempt of that very item, in the current view of the learning path, may set its result.
 */
final class ExerciseLearnpathAttemptTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/lp/lp_view.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('oLP');
        parent::tearDown();
    }

    public function testOnlyTheLastFinishedAttemptOfTheItemSetsItsResult(): void
    {
        [$user, $course] = $this->openCourse();
        $courseId = (int) $course->getId();

        $quizId = $this->insertQuiz();
        $nodeId = (int) $course->getResourceNode()->getId();
        $lpId = $this->insertLp($nodeId);
        $itemId = $this->insert('c_lp_item', [
            'lp_id' => $lpId, 'title' => 'Exam', 'item_type' => 'quiz', 'ref' => '', 'path' => (string) $quizId,
            'min_score' => 0, 'max_score' => 10, 'display_order' => 1, 'launch_data' => '', 'lvl' => 0,
        ]);
        $view = ['user_id' => $user->getId(), 'lp_id' => $lpId, 'c_id' => $courseId, 'last_item' => 0];
        $previousViewId = $this->insert('c_lp_view', $view + ['view_count' => 1]);
        $viewId = $this->insert('c_lp_view', $view + ['view_count' => 2]);
        $previousItemViewId = $this->insertItemView($itemId, $previousViewId);
        $itemViewId = $this->insertItemView($itemId, $viewId);
        ChamiloSession::write('oLP', $this->openLp($lpId, $viewId));

        $own = [
            'exe_user_id' => $user->getId(), 'c_id' => $courseId, 'exe_exo_id' => $quizId,
            'score' => 99, 'max_score' => 100, 'orig_lp_id' => $lpId, 'orig_lp_item_id' => $itemId,
            'orig_lp_item_view_id' => $itemViewId,
        ];
        $refused = [
            'other test' => $this->insertAttempt(['exe_exo_id' => $this->insertQuiz()] + $own),
            'outside the learning path' => $this->insertAttempt(['orig_lp_id' => 0, 'orig_lp_item_id' => 0] + $own),
            'other item' => $this->insertAttempt(['orig_lp_item_id' => $itemId + 1000] + $own),
            'older attempt' => $this->insertAttempt($own),
        ];
        $last = $this->insertAttempt(['score' => 3, 'max_score' => 12] + $own);
        $refused['running attempt'] = $this->insertAttempt(['status' => 'incomplete'] + $own);
        $refused['previous view of the learning path'] = $this->insertAttempt(['orig_lp_item_view_id' => $previousItemViewId] + $own);

        foreach ($refused as $case => $exeId) {
            $this->assertFalse(Exercise::saveExerciseInLp($itemId, $exeId, $courseId), $case);
        }
        $this->assertSame(
            ['score' => 0.0, 'status' => 'not attempted', 'max_score' => 10.0],
            $this->itemResult($itemViewId)
        );

        Exercise::saveExerciseInLp($itemId, $last, $courseId);

        // The maximum score follows the test, which may have changed since it was added to the learning path.
        $this->assertSame(['score' => 3.0, 'status' => 'completed', 'max_score' => 12.0], $this->itemResult($itemViewId));
    }

    public function testTheTimeLimitOfTheResultsDoesNotKeepAnAttemptOpen(): void
    {
        [$user, $course] = $this->openCourse();
        $courseId = (int) $course->getId();
        $quizId = $this->insertQuiz();
        $this->limitResultsToMinutes($quizId, 5);

        Container::$twig = self::getContainer()->get('twig');
        $exercise = new Exercise($courseId);
        $this->assertTrue($exercise->read($quizId));
        $exeId = $this->insertAttempt([
            'exe_user_id' => $user->getId(), 'c_id' => $courseId, 'exe_exo_id' => $quizId, 'status' => 'incomplete',
            'score' => 0, 'max_score' => 1, 'orig_lp_id' => 0,
            'orig_lp_item_id' => 0,
        ]);

        // The last answer is older than the limit when the learner ends the test.
        ob_start();
        $stats = ExerciseLib::displayQuestionListByAttempt($exercise, $exeId, true);
        ob_end_clean();

        $this->assertIsArray($stats);
        $this->assertSame('', $this->conn->fetchOne('SELECT status FROM track_e_exercises WHERE exe_id = ?', [$exeId]));

        // Once the attempt is finished, the limit hides its results.
        $this->conn->update('track_e_exercises', ['exe_date' => '2020-01-01 10:00:00'], ['exe_id' => $exeId]);
        ob_start();
        $stats = ExerciseLib::displayQuestionListByAttempt($exercise, $exeId, true);
        ob_end_clean();

        $this->assertFalse($stats);
    }

    public function testAnswersAreSavedOnlyInARunningAttemptOfTheTest(): void
    {
        [$user, $course] = $this->openCourse();
        $quizId = $this->insertQuiz();
        $exercise = new Exercise((int) $course->getId());
        $this->assertTrue($exercise->read($quizId));
        $attempt = fn (array $values): array => $exercise->get_stat_track_exercise_info_by_exe_id($this->insertAttempt($values + [
            'exe_user_id' => $user->getId(), 'c_id' => $course->getId(), 'exe_exo_id' => $quizId, 'status' => 'incomplete',
            'score' => 0, 'max_score' => 1, 'orig_lp_id' => 0, 'orig_lp_item_id' => 0,
        ]));

        $this->assertTrue($exercise->canSaveAnswersInAttempt($attempt([])));
        $refused = [
            'other test' => ['exe_exo_id' => $this->insertQuiz()],
            'other course' => ['c_id' => $this->createCourse('other '.uniqid())->getId()],
            'other session' => ['session_id' => $this->createSession('other '.uniqid())->getId()],
        ];
        foreach ($refused as $case => $values) {
            $this->assertFalse($exercise->canSaveAnswersInAttempt($attempt($values)), $case);
            $this->assertFalse($exercise->isAttemptOfRequest($attempt($values)), $case);
        }

        // The page of a finished attempt goes to its results.
        $this->assertFalse($exercise->canSaveAnswersInAttempt($attempt(['status' => ''])));
        $this->assertTrue($exercise->isAttemptOfRequest($attempt(['status' => ''])));

        $afterLimit = fn (int $seconds): array => $attempt(['expired_time_control' => gmdate('Y-m-d H:i:s', time() - $seconds)]);
        $exercise->expired_time = 10;
        $this->assertTrue($exercise->canSaveAnswersInAttempt($afterLimit(-60)));
        // The clock of the page stops, shows a warning for five seconds and only then sends the answers.
        $this->assertTrue($exercise->canSaveAnswersInAttempt($afterLimit(6)));
        $this->assertFalse($exercise->canSaveAnswersInAttempt($afterLimit(60)));

        $exercise->expired_time = 0;
        $this->assertTrue($exercise->canSaveAnswersInAttempt($afterLimit(60)), 'the teacher removed the time limit');
    }

    /**
     * @return array{0: User, 1: Course}
     */
    private function openCourse(): array
    {
        $user = $this->getUser('admin');
        $course = $this->createCourse('lp attempt '.uniqid());
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        ChamiloSession::write('_real_cid', (int) $course->getId());
        ChamiloSession::write('_cid', $course->getCode());
        ChamiloSession::write('_course', api_get_course_info($course->getCode()));
        ChamiloSession::write('sid', 0);

        return [$user, $course];
    }

    private function limitResultsToMinutes(int $quizId, int $minutes): void
    {
        $now = '2020-01-01 00:00:00';
        $this->conn->insert('extra_field', [
            'item_type' => ExtraField::EXERCISE_FIELD_TYPE, 'value_type' => ExtraField::FIELD_TYPE_TEXT,
            'variable' => 'results_available_for_x_minutes', 'display_text' => 'Results limit', 'visible_to_self' => 1,
            'visible_to_others' => 1, 'changeable' => 1, 'filter' => 0, 'created_at' => $now,
        ]);
        $this->conn->insert('extra_field_values', [
            'field_id' => (int) $this->conn->lastInsertId(), 'item_id' => $quizId, 'field_value' => (string) $minutes,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function insertItemView(int $itemId, int $viewId): int
    {
        return $this->insert('c_lp_item_view', [
            'lp_item_id' => $itemId, 'lp_view_id' => $viewId, 'view_count' => 1, 'start_time' => 0, 'total_time' => 0,
            'score' => 0, 'status' => 'not attempted',
        ]);
    }

    /**
     * @return array{score: float, status: string, max_score: float}
     */
    private function itemResult(int $itemViewId): array
    {
        $row = $this->conn->fetchAssociative(
            'SELECT v.score, v.status, i.max_score FROM c_lp_item_view v
            INNER JOIN c_lp_item i ON i.iid = v.lp_item_id WHERE v.iid = ?',
            [$itemViewId]
        );
        $this->assertIsArray($row);

        return [
            'score' => (float) $row['score'],
            'status' => (string) $row['status'],
            'max_score' => (float) $row['max_score'],
        ];
    }

    private function openLp(int $lpId, int $viewId): object
    {
        return new class($lpId, $viewId) {
            public function __construct(
                private int $lpId,
                private int $viewId
            ) {}

            public function get_id(): int
            {
                return $this->lpId;
            }

            public function get_view_id(): int
            {
                return $this->viewId;
            }
        };
    }

    private function insertQuiz(): int
    {
        return $this->insert('c_quiz', [
            'title' => 'Test', 'type' => 1, 'random' => 0, 'random_answers' => 0, 'results_disabled' => 0,
            'max_attempt' => 0, 'feedback_type' => 0, 'expired_time' => 0, 'propagate_neg' => 0, 'review_answers' => 0,
            'random_by_category' => 0, 'display_category_name' => 0, 'hide_question_title' => 0,
            'page_result_configuration' => '[]', 'text_when_finished' => '', 'text_when_finished_failure' => '',
        ]);
    }

    private function insertLp(int $nodeId): int
    {
        return $this->insert('c_lp', [
            'resource_node_id' => $nodeId, 'lp_type' => 1, 'title' => 'Learning path', 'path' => '',
            'force_commit' => 0, 'content_maker' => '', 'content_license' => '', 'js_lib' => '', 'debug' => 0,
            'theme' => '', 'author' => '', 'prerequisite' => 0, 'hide_toc_frame' => 0, 'seriousgame_mode' => 0,
            'autolaunch' => 0, 'max_attempts' => 0, 'subscribe_users' => 0, 'created_on' => '2020-01-01 00:00:00',
            'modified_on' => '2020-01-01 00:00:00',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insertAttempt(array $values): int
    {
        return $this->insert('track_e_exercises', $values + [
            'exe_date' => '2020-01-01 10:00:00', 'user_ip' => '10.0.0.1', 'status' => '', 'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0, 'exe_duration' => 0,
            'orig_lp_item_view_id' => 0, 'questions_to_check' => '',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insert(string $table, array $values): int
    {
        $this->conn->insert($table, $values);

        return (int) $this->conn->lastInsertId();
    }
}
