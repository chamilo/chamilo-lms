<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Exercise;
use SortableTableFromArrayConfig;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Wave 3 pins for exercise.class.php, written and run green against the raw-SQL code BEFORE it was migrated:
 * getRandomList() (ORDER BY RAND()) and which attempts cleanResults(), generateStats(), get_stat_track_exercise_info()
 * and exerciseGridResource() keep or touch per session context. Fixture titles start with "w3_".
 */
final class ExerciseWave3CharacterizationTest extends KernelTestCase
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
        $request = Request::create('/main/exercise/exercise.class.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
        // Same named lock as ExerciseSaveDeleteCharacterizationTest: resource_node inserts deadlock in parallel.
        $this->conn->fetchOne("SELECT GET_LOCK('chamilo_test_resource_nodes', 300)");
        $_SERVER['HTTP_USER_AGENT'] = 'w3_agent';
        $_SERVER['REQUEST_URI'] = '/w3_uri';
        unset($_REQUEST['learnpath_id'], $_REQUEST['learnpath_item_id'], $_REQUEST['learnpath_item_view_id'], $_POST['language']);
        ChamiloSession::erase('questionList');
        $this->setContext($this->getUser('admin'), $this->getCourse(1));
        $admin = $this->getUser('admin');
        $container->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('questionList');
        $this->conn->fetchOne("SELECT RELEASE_LOCK('chamilo_test_resource_nodes')");
        parent::tearDown();
    }

    private function setContext(User $user, Course $course, int $sessionId = 0): void
    {
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        ChamiloSession::write('_real_cid', $course->getId());
        ChamiloSession::write('_cid', $course->getCode());
        ChamiloSession::write('_course', api_get_course_info($course->getCode()));
        ChamiloSession::write('sid', $sessionId);
        ChamiloSession::erase('login_as');
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function savedExercise(string $title = 'w3_quiz'): Exercise
    {
        $exercise = new Exercise();
        $exercise->updateTitle($title);
        $exercise->save();
        $this->assertGreaterThan(0, $exercise->getId());

        return $exercise;
    }

    private function reread(int $id): Exercise
    {
        $e = new Exercise();
        $this->assertTrue($e->read($id, true));

        return $e;
    }

    private function makeSession(): int
    {
        $this->conn->insert('session', [
            'title' => 'w3_session_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function makeQuestion(string $title): int
    {
        $this->conn->insert('c_quiz_question', ['question' => $title, 'ponderation' => 10.0, 'position' => 0, 'type' => 1, 'level' => 0, 'mandatory' => 0]);

        return (int) $this->conn->lastInsertId();
    }

    private function link(int $quizId, int $questionId, int $order): void
    {
        $this->conn->insert('c_quiz_rel_question', ['quiz_id' => $quizId, 'question_id' => $questionId, 'question_order' => $order]);
    }

    private function exe(int $quizId, ?int $session, float $score, string $status = 'completed', int $user = 2, int $lp = 0, string $date = '2020-01-02 10:00:00'): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => $user, 'c_id' => 1, 'session_id' => $session, 'exe_exo_id' => $quizId,
            'exe_date' => $date, 'score' => $score, 'max_score' => 10.0, 'user_ip' => '10.0.0.1',
            'status' => $status, 'data_tracking' => '', 'start_date' => $date, 'steps_counter' => 0,
            'orig_lp_id' => $lp, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);
        $exeId = (int) $this->conn->lastInsertId();
        $this->conn->insert('track_e_attempt', [
            'exe_id' => $exeId, 'user_id' => $user, 'question_id' => 1, 'answer' => 'a', 'teacher_comment' => '',
            'marks' => 1, 'position' => 1, 'tms' => '2020-01-01 10:00:00', 'seconds_spent' => 0,
        ]);

        return $exeId;
    }

    private function exists(int $exeId): bool
    {
        return 1 === (int) $this->conn->fetchOne('SELECT COUNT(*) FROM track_e_exercises WHERE exe_id = ?', [$exeId]);
    }

    private function attemptsOf(int $exeId): int
    {
        return (int) $this->conn->fetchOne('SELECT COUNT(*) FROM track_e_attempt WHERE exe_id = ?', [$exeId]);
    }

    // ---------------------------------------------------------------- getRandomList

    public function testGetRandomListLimitsToTheConfiguredNumberAndNeverInventsQuestions(): void
    {
        $e = $this->savedExercise('w3_random');
        $q = [];
        foreach ([3, 1, 2] as $i => $order) {
            $q[$i] = $this->makeQuestion('w3_rq_'.$i);
            $this->link($e->getId(), $q[$i], $order);
        }
        $other = $this->savedExercise('w3_random_other');
        $this->link($other->getId(), $this->makeQuestion('w3_rq_foreign'), 1);
        $e = $this->reread($e->getId());

        $e->random = 0;
        $this->assertSame([], $e->getRandomList(), 'LIMIT 0: nothing is selected when random is 0');

        $e->random = 10;
        $all = $e->getRandomList();
        sort($all);
        $expected = $q;
        sort($expected);
        $this->assertEquals($expected, $all, 'more than available: every question of this quiz, once');
        $this->assertCount(3, array_unique($all));

        $e->random = 1;
        $this->assertCount(1, $e->getRandomList());

        $e->random = -1;
        $this->assertCount(3, $e->getRandomList());

        $e->random = 1;
        $this->assertEquals([$q[1], $q[2], $q[0]], $e->getRandomList(true), 'admin view: question_order, no limit');
        $this->assertSame('integer', \gettype($e->getRandomList(true)[0]), 'ids come back as integers');
    }

    // ---------------------------------------------------------------- cleanResults per session context

    public function testCleanResultsInASessionOnlyTouchesThatSession(): void
    {
        $quiz = (int) $this->savedExercise('w3_clean')->getId();
        $sidA = $this->makeSession();
        $sidB = $this->makeSession();
        $base = $this->exe($quiz, null, 1.0);
        $inA1 = $this->exe($quiz, $sidA, 2.0);
        $inA2 = $this->exe($quiz, $sidA, 3.0);
        $inALp = $this->exe($quiz, $sidA, 4.0, 'completed', 2, 77);
        $inB = $this->exe($quiz, $sidB, 5.0);
        $inAItem = $this->exe($quiz, $sidA, 4.5);
        $this->conn->executeStatement('UPDATE track_e_exercises SET orig_lp_item_id = 88 WHERE exe_id = ?', [$inAItem]);

        $this->setContext($this->getUser('admin'), $this->getCourse(1), $sidA);
        $this->assertSame(2, $this->reread($quiz)->cleanResults());

        $this->assertFalse($this->exists($inA1));
        $this->assertFalse($this->exists($inA2));
        $this->assertSame(0, $this->attemptsOf($inA1), 'their answers go too');
        $this->assertTrue($this->exists($inALp), 'LP attempts of the session are kept by default');
        $this->assertTrue($this->exists($inAItem), 'an attempt with an LP item is an LP attempt too');
        $this->assertTrue($this->exists($base), 'base course attempts are not session ones');
        $this->assertTrue($this->exists($inB), 'another session');
        $this->assertSame(1, $this->attemptsOf($base));
        $this->assertSame(1, $this->attemptsOf($inB));

        $this->assertSame(2, $this->reread($quiz)->cleanResults(true), 'with LP tests: the remaining ones of the session');
        $this->assertFalse($this->exists($inALp));
        $this->assertFalse($this->exists($inAItem));
        $this->assertTrue($this->exists($inB));
    }

    public function testCleanResultsInTheBaseCourseKeepsEverySessionAttempt(): void
    {
        $quiz = (int) $this->savedExercise('w3_clean_base')->getId();
        $sid = $this->makeSession();
        $base = $this->exe($quiz, null, 1.0);
        $inSession = $this->exe($quiz, $sid, 2.0);

        $this->assertSame(1, $this->reread($quiz)->cleanResults());

        $this->assertFalse($this->exists($base));
        $this->assertTrue($this->exists($inSession));
        $this->assertSame(1, $this->attemptsOf($inSession));
    }

    // ---------------------------------------------------------------- get_stat_track_exercise_info per session

    public function testStatTrackExerciseInfoInTheBaseCourseIgnoresSessionAttemptsAndViceVersa(): void
    {
        $quiz = (int) $this->savedExercise('w3_stat')->getId();
        $sid = $this->makeSession();
        $inSession = $this->exe($quiz, $sid, 1.0, 'incomplete', 1);
        $this->assertSame([], $this->reread($quiz)->get_stat_track_exercise_info(), 'base course: the session attempt is not seen');

        $base = $this->exe($quiz, null, 1.0, 'incomplete', 1);
        $this->assertSame($base, (int) $this->reread($quiz)->get_stat_track_exercise_info()['exe_id']);

        $this->setContext($this->getUser('admin'), $this->getCourse(1), $sid);
        $row = $this->reread($quiz)->get_stat_track_exercise_info();
        $this->assertSame($inSession, (int) $row['exe_id']);
        $this->assertSame(1, $row['num_exe']);

        $onlyBase = (int) $this->savedExercise('w3_stat_base_only')->getId();
        $this->exe($onlyBase, null, 1.0, 'incomplete', 1);
        $this->assertSame([], $this->reread($onlyBase)->get_stat_track_exercise_info(), 'in a session: no fallback to the base course');
    }

    // ---------------------------------------------------------------- generateStats (not in a learning path)

    /**
     * @return array{0: int, 1: int} quiz id and the id of its gradebook link
     */
    private function gradedQuiz(?int $sid): array
    {
        $this->setSetting('gradebook.allow_gradebook_stats', 'true');
        $e = $this->savedExercise('w3_stats_'.uniqid());
        $id = (int) $e->getId();
        $this->link($id, $this->makeQuestion('w3_sq'), 1);
        $this->conn->executeStatement('DELETE FROM course_rel_user WHERE user_id = 2 AND c_id = 1');
        $this->conn->insert('course_rel_user', ['user_id' => 2, 'c_id' => 1, 'relation_type' => 0, 'status' => 5, 'progress' => 0]);
        if (null !== $sid) {
            $this->conn->insert('session_rel_course', ['session_id' => $sid, 'c_id' => 1, 'nbr_users' => 0, 'position' => 0]);
            $this->conn->insert('session_rel_course_rel_user', ['session_id' => $sid, 'c_id' => 1, 'user_id' => 2, 'status' => 0, 'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0]);
        }
        $this->conn->insert('gradebook_category', [
            'c_id' => 1, 'session_id' => $sid, 'title' => 'w3_gb_cat', 'weight' => 100, 'visible' => 1, 'locked' => 0,
            'generate_certificates' => 0, 'is_requirement' => 0, 'calculation_mode' => 'weighted_average',
        ]);
        $categoryId = (int) $this->conn->lastInsertId();
        $nodeId = (int) $this->conn->fetchOne('SELECT resource_node_id FROM c_quiz WHERE iid = ?', [$id]);
        $this->conn->insert('gradebook_link', [
            'ref_id' => $nodeId, 'c_id' => 1, 'category_id' => $categoryId,
            'type' => LINK_EXERCISE, 'created_at' => '2020-01-01 00:00:00', 'weight' => 10, 'visible' => 1, 'locked' => 0,
        ]);

        return [$id, (int) $this->conn->lastInsertId()];
    }

    public function testGenerateStatsInASessionCountsOnlyThatSessionsNonLpAttempts(): void
    {
        $sid = $this->makeSession();
        $otherSid = $this->makeSession();
        [$id, $linkId] = $this->gradedQuiz($sid);
        $this->exe($id, $sid, 2.0);
        $this->exe($id, $sid, 6.0);                       // latest by exe_id: counts
        $this->exe($id, $sid, 9.0, 'incomplete');
        $this->exe($id, $sid, 9.1, 'completed', 2, 55);   // inside an LP
        $this->exe($id, null, 9.5);                       // base course
        $this->exe($id, $otherSid, 9.7);                  // another session

        $this->setContext($this->getUser('admin'), $this->getCourse(1), $sid);
        $this->reread($id)->generateStats($id, api_get_course_info(), $sid);

        $link = $this->conn->fetchAssociative('SELECT * FROM gradebook_link WHERE id = ?', [$linkId]);
        $this->assertSame(6.0, (float) $link['best_score']);
        $this->assertSame(6.0, (float) $link['average_score']);
        $this->assertEquals([2 => 6], json_decode((string) $link['user_score_list'], true));
    }

    public function testGenerateStatsInTheBaseCourseIgnoresSessionAttempts(): void
    {
        $sid = $this->makeSession();
        [$id, $linkId] = $this->gradedQuiz(null);
        $this->exe($id, null, 4.0);
        $this->exe($id, $sid, 9.0);

        $this->reread($id)->generateStats($id, api_get_course_info(), 0);

        $link = $this->conn->fetchAssociative('SELECT * FROM gradebook_link WHERE id = ?', [$linkId]);
        $this->assertSame(4.0, (float) $link['best_score']);
        $this->assertEquals([2 => 4], json_decode((string) $link['user_score_list'], true));
    }

    // ---------------------------------------------------------------- learner list: attempts per session context

    public function testLearnerListCountsOnlyTheAttemptsOfTheCurrentSession(): void
    {
        $admin = $this->getAdmin();
        $course = $this->createCourse('w3 grid attempts');
        $quiz = (new CQuiz())->setTitle('w3_grid_quiz')->setParent($course)->setCreator($admin)->addCourseLink($course);
        self::getContainer()->get(CQuizRepository::class)->create($quiz);
        $quizId = (int) $quiz->getIid();

        $student = $this->createUser('w3_grid_student');
        $student->setStatus(STUDENT);
        $this->getEntityManager()->flush();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($student, 'main', $student->getRoles())
        );
        $uid = (int) $student->getId();
        $cid = (int) $course->getId();
        $sid = $this->makeSession();

        $attempt = function (?int $session, string $status = 'completed', int $lp = 0, int $user = 0) use ($quizId, $uid, $cid): void {
            $date = '2020-01-02 10:00:00';
            $this->conn->insert('track_e_exercises', [
                'exe_user_id' => $user ?: $uid, 'c_id' => $cid, 'session_id' => $session, 'exe_exo_id' => $quizId,
                'exe_date' => $date, 'score' => 1, 'max_score' => 2, 'user_ip' => '10.0.0.1',
                'status' => $status, 'data_tracking' => '', 'start_date' => $date, 'steps_counter' => 0,
                'orig_lp_id' => $lp, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
                'questions_to_check' => '',
            ]);
        };
        $attempt(null);
        $attempt(null);
        $attempt(null, 'incomplete');
        $attempt(null, 'completed', 9);
        $attempt(null, 'completed', 0, 1);   // another user
        $attempt($sid);

        $attempts = function (int $session) use ($course, $uid, $cid): int {
            ChamiloSession::write('_user', ['id' => $uid, 'user_id' => $uid, 'status' => STUDENT]);
            ChamiloSession::write('_real_cid', $cid);
            ChamiloSession::write('_cid', $course->getCode());
            ChamiloSession::write('_course', api_get_course_info($course->getCode()));
            ChamiloSession::write('sid', $session);
            $table = Exercise::exerciseGridResource(0, '', $uid, $cid, $session, true, 0, 0, 0, null, true);
            $this->assertInstanceOf(SortableTableFromArrayConfig::class, $table);
            $mine = array_values(array_filter($table->get_table_data(), static fn (array $r): bool => str_contains((string) $r[0], 'w3_grid_quiz')));
            $this->assertCount(1, $mine);

            return (int) $mine[0][1];
        };

        $this->assertSame(2, $attempts(0), 'base course: completed, non-LP attempts of the user with no session');
        $this->assertSame(1, $attempts($sid), 'in a session: only that session');
    }

    // ---------------------------------------------------------------- manage_answer: calculated answer rescored from the stored attempt

    /**
     * A calculated answer attempt stores the drawn variables and the student's value per formula
     * ("wording@@@#a:2;#b:3;=res:answer:expected:min:max:correct;"). Rereading it scores each formula again
     * against the question as it is now, so a teacher's later fix of a formula reaches the existing attempts,
     * and neither the expected value nor the correct flag stored in the row is trusted.
     */
    public function testManageAnswerCalculatedAnswerRescoresTheFirstStoredAttemptAgainstTheCurrentFormulas(): void
    {
        $quiz = (int) $this->savedExercise('w3_calc')->getId();
        $this->conn->insert('c_quiz_question', ['question' => 'w3_calc_q', 'ponderation' => 5.0, 'position' => 0, 'type' => CALCULATED_ANSWER, 'level' => 0, 'mandatory' => 0, 'extra' => '']);
        $q = (int) $this->conn->lastInsertId();
        $this->conn->insert('c_quiz_rel_question', ['quiz_id' => $quiz, 'question_id' => $q, 'question_order' => 1]);
        $definition = static fn (string $formula): string => 'Sum of [#a] and [#b] is [=res]@@@#a:1-10::0;#b:1-10::0;=res:'.$formula.':0:digit:0:5;';
        $this->conn->insert('c_quiz_answer', ['question_id' => $q, 'answer' => $definition('a+b'), 'correct' => 0, 'comment' => '', 'ponderation' => 5.0, 'position' => 1]);

        $newAttempt = function (string $formulaPart) use ($quiz, $q): int {
            $this->conn->insert('track_e_exercises', [
                'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => $quiz,
                'exe_date' => '2020-01-01 10:00:00', 'score' => 0, 'max_score' => 10, 'user_ip' => '10.0.0.1',
                'status' => '', 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
                'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
                'questions_to_check' => '',
            ]);
            $exe = (int) $this->conn->lastInsertId();
            foreach (['#a:2;#b:3;'.$formulaPart, '#a:2;#b:3;=res:5:5:5:5:1;'] as $stored) {
                // The second row (a right answer) comes later and must not be the one read.
                $this->conn->insert('track_e_attempt', [
                    'exe_id' => $exe, 'user_id' => 1, 'question_id' => $q, 'answer' => 'w3 wording@@@'.$stored,
                    'teacher_comment' => '', 'marks' => 0, 'position' => 0, 'tms' => '2020-01-01 10:00:00', 'seconds_spent' => 0,
                ]);
            }

            return $exe;
        };
        $score = function (int $exe) use ($quiz, $q): float {
            $result = $this->reread($quiz)->manage_answer($exe, $q, null, 'exercise_show', [], false, true, false, 0);
            $this->assertIsArray($result);

            return (float) $result['score'];
        };

        $right = $newAttempt('=res:5:999:999:999:0;');
        $wrong = $newAttempt('=res:6:6:6:6:1;');
        $blank = $newAttempt('=res:?:5:5:5:0;');

        $this->assertSame(5.0, $score($right), 'a + b = 5: scored, although the row stored another expected value and correct = 0');
        $this->assertSame(0.0, $score($wrong), 'a wrong value scores nothing, although the row stored correct = 1');
        $this->assertSame(0.0, $score($blank), 'an unanswered formula scores nothing');

        $this->conn->update('c_quiz_answer', ['answer' => $definition('a*b')], ['question_id' => $q]);

        $this->assertSame(0.0, $score($right), 'after the teacher changed the formula to a * b, 5 is wrong');
        $this->assertSame(5.0, $score($wrong), 'and 6 is right');
    }
}
