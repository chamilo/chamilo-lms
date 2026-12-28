<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Exercise;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization tests of the Exercise functions that the other Exercise*CharacterizationTest files do not reach
 * (the LP branch of generateStats(), processCreation(), enableAutoLaunch(), manage_answer()). Written and run
 * green against the Database::query() code BEFORE it was migrated to DQL. Fixture titles start with "x3_".
 */
final class ExerciseTier3CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private ?int $lpId = null;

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
        $_SERVER['HTTP_USER_AGENT'] = 'x3_agent';
        $_SERVER['REQUEST_URI'] = '/x3_uri';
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

    private function savedExercise(string $title = 'x3_quiz'): Exercise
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
            'title' => 'x3_session_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function lpItemOfQuiz(int $quizId, string $title): int
    {
        $now = '2020-01-01 00:00:00';
        if (null !== $this->lpId) {
            return $this->itemInLp($this->lpId, $quizId, $title);
        }
        $this->conn->insert('c_lp', [
            'resource_node_id' => 1, 'lp_type' => 1, 'title' => 'x3_lp', 'path' => '', 'force_commit' => 0,
            'content_maker' => '', 'content_license' => '', 'js_lib' => '', 'debug' => 0, 'theme' => '',
            'author' => '', 'prerequisite' => 0, 'hide_toc_frame' => 0, 'seriousgame_mode' => 0, 'autolaunch' => 0,
            'max_attempts' => 0, 'subscribe_users' => 0, 'created_on' => $now, 'modified_on' => $now,
        ]);
        $this->lpId = (int) $this->conn->lastInsertId();
        $this->conn->insert('resource_link', [
            'resource_node_id' => 1, 'c_id' => 1, 'visibility' => 2, 'display_order' => 0,
            'resource_type_group' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $this->itemInLp($this->lpId, $quizId, $title);
    }

    private function itemInLp(int $lpId, int $quizId, string $title): int
    {
        $this->conn->insert('c_lp_item', [
            'lp_id' => $lpId, 'title' => $title, 'item_type' => 'quiz', 'ref' => '', 'path' => (string) $quizId,
            'min_score' => 0, 'max_score' => 7, 'display_order' => 1, 'launch_data' => '', 'lvl' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    // ---------------------------------------------------------------- enableAutoLaunch

    // ---------------------------------------------------------------- processCreation

    private function fakeForm(array $values): object
    {
        return new class($values) {
            public function __construct(
                private array $values
            ) {}

            public function getSubmitValue(string $name): mixed
            {
                return $this->values[$name] ?? null;
            }

            public function getSubmitValues(): array
            {
                return $this->values;
            }
        };
    }

    // ---------------------------------------------------------------- generateStats, learning path branch

    // ---------------------------------------------------------------- wide "SELECT *" row shapes

    // ---------------------------------------------------------------- manage_answer (from the database)

    private function makeQuestion(string $title, int $type, float $weight, string $extra = ''): int
    {
        $this->conn->insert('c_quiz_question', [
            'question' => $title, 'ponderation' => $weight, 'position' => 0, 'type' => $type, 'level' => 0,
            'mandatory' => 0, 'extra' => $extra,
        ]);
        $questionId = (int) $this->conn->lastInsertId();
        $this->conn->insert('c_quiz_rel_question', ['quiz_id' => $this->quizId, 'question_id' => $questionId, 'question_order' => 1]);

        return $questionId;
    }

    private function makeAnswer(int $questionId, string $text, int $correct, float $weight, int $position, array $o = []): int
    {
        $this->conn->insert('c_quiz_answer', $o + [
            'question_id' => $questionId, 'answer' => $text, 'correct' => $correct, 'comment' => '',
            'ponderation' => $weight, 'position' => $position,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(int $exeId, int $questionId, string $answer, float $marks = 0.0, int $position = 0): void
    {
        $this->conn->insert('track_e_attempt', [
            'exe_id' => $exeId, 'user_id' => 1, 'question_id' => $questionId, 'answer' => $answer,
            'teacher_comment' => '', 'marks' => $marks, 'position' => $position, 'tms' => '2020-01-01 10:00:00',
            'seconds_spent' => 0,
        ]);
    }

    private function newAttemptRow(float $score = 0.0): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => $this->quizId,
            'exe_date' => '2020-01-01 10:00:00', 'score' => $score, 'max_score' => 10, 'user_ip' => '10.0.0.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private ?int $quizId = null;

    /**
     * Calls manage_answer() the way the result pages do (everything read back from the database, nothing echoed).
     */
    private function fromDatabase(int $exeId, int $questionId, bool $saveResults = false, int $propagateNeg = 0): array
    {
        $e = $this->reread((int) $this->quizId);
        $result = $e->manage_answer(
            $exeId,
            $questionId,
            null,
            'exercise_show',
            [],
            $saveResults,
            true,
            false,
            $propagateNeg
        );
        $this->assertIsArray($result);

        return $result;
    }

    private function newQuiz(): void
    {
        $this->quizId = $this->savedExercise('x3_manage_answer')->getId();
    }

    private function makeOption(int $questionId, string $title, int $position): int
    {
        $this->conn->insert('c_quiz_question_option', ['question_id' => $questionId, 'title' => $title, 'position' => $position]);

        return (int) $this->conn->lastInsertId();
    }

    private function hotspotRow(int $exeId, int $questionId, int $answerId, int $correct, string $coords = '1;1/2;2'): void
    {
        $this->conn->insert('track_e_hotspot', [
            'c_id' => 1, 'hotspot_user_id' => 1, 'hotspot_exe_id' => $exeId, 'hotspot_question_id' => $questionId,
            'hotspot_answer_id' => $answerId, 'hotspot_correct' => $correct, 'hotspot_coordinate' => $coords,
        ]);
    }

    public function testManageAnswerHotSpotScoresTheHotspotRowsOfTheAttempt(): void
    {
        $this->newQuiz();
        foreach ([HOT_SPOT => [4.0, 2.0], HOT_SPOT_COMBINATION => [4.0, 0.0]] as $type => [$both, $first]) {
            $q = $this->makeQuestion('x3_hot'.$type, $type, 4.0);
            $h1 = $this->makeAnswer($q, 'Zone 1', 1, 2.0, 1, ['hotspot_coordinates' => '0;0|10|10', 'hotspot_type' => 'square']);
            $h2 = $this->makeAnswer($q, 'Zone 2', 2, 2.0, 2, ['hotspot_coordinates' => '20;20|10|10', 'hotspot_type' => 'square']);
            $rows = function (int $a, int $b) use ($q, $h1, $h2): int {
                $exe = $this->newAttemptRow();
                $this->hotspotRow($exe, $q, $h1, $a, '5;5');
                $this->hotspotRow($exe, $q, $h2, $b, '25;25');

                return $exe;
            };
            $this->assertEquals($both, $this->fromDatabase($rows(1, 1), $q)['score'], 'type '.$type);
            $this->assertEquals($first, $this->fromDatabase($rows(1, 0), $q)['score'], 'type '.$type);
            $this->assertEquals(0, $this->fromDatabase($rows(0, 0), $q)['score'], 'type '.$type);
            $this->assertEquals(0, $this->fromDatabase($this->newAttemptRow(), $q)['score'], 'type '.$type.': no hotspot row');
            // Rows of the same hotspot saved twice: the oldest (lowest hotspot_id) one counts.
            $twice = $rows(0, 1);
            $this->hotspotRow($twice, $q, $h1, 1, '5;5');
            // The first row of an answer wins: h1 stays wrong, h2 right.
            $this->assertEquals(HOT_SPOT === $type ? 2.0 : 0.0, $this->fromDatabase($twice, $q)['score'], 'type '.$type);

            // A stored "correct" flag is worth nothing when the stored point is outside the zone.
            $forged = $this->newAttemptRow();
            $this->hotspotRow($forged, $q, $h1, 1, '100;100');
            $this->hotspotRow($forged, $q, $h2, 1, '');
            $this->assertEquals(0, $this->fromDatabase($forged, $q)['score'], 'type '.$type);
        }
    }

    public function testManageAnswerHotSpotIgnoresChoiceFlagsThatAreNotZones(): void
    {
        $this->newQuiz();
        foreach ([HOT_SPOT, HOT_SPOT_COMBINATION] as $type) {
            $q = $this->makeQuestion('x3_hot_live'.$type, $type, 4.0);
            $h1 = $this->makeAnswer($q, 'Zone 1', 1, 2.0, 1, ['hotspot_coordinates' => '0;0|10|10', 'hotspot_type' => 'square']);
            $h2 = $this->makeAnswer($q, 'Zone 2', 2, 2.0, 2, ['hotspot_coordinates' => '20;20|10|10', 'hotspot_type' => 'square']);
            $submit = fn (array $choice): float => (float) $this->reread((int) $this->quizId)->manage_answer(
                $this->newAttemptRow(),
                $q,
                $choice,
                'exercise_show',
                $choice,
                false,
                false,
                false,
                0
            )['score'];

            $this->assertSame(4.0, $submit([$h1 => '5;5', $h2 => '25;25']), 'type '.$type);
            $this->assertSame(0.0, $submit([$h1 => '100;100', $h2 => '100;100', 999998 => 1, 999999 => 1]), 'type '.$type);
        }
    }

    public function testManageAnswerHotSpotFallsBackOnTheLegacyAnswerNumbers(): void
    {
        $this->newQuiz();
        $q = $this->makeQuestion('x3_hot_legacy', HOT_SPOT, 4.0);
        $this->makeAnswer($q, 'Zone 1', 1, 2.0, 1, ['hotspot_coordinates' => '0;0|10|10', 'hotspot_type' => 'square']);
        $this->makeAnswer($q, 'Zone 2', 2, 2.0, 2, ['hotspot_coordinates' => '20;20|10|10', 'hotspot_type' => 'square']);
        // Attempts saved by older versions: hotspot_answer_id is the position of the answer (1, 2), not its iid.
        $exe = $this->newAttemptRow();
        $this->hotspotRow($exe, $q, 1, 1, '5;5');
        $this->hotspotRow($exe, $q, 2, 0, '25;25');
        $this->assertEquals(2.0, $this->fromDatabase($exe, $q)['score']);
        $both = $this->newAttemptRow();
        $this->hotspotRow($both, $q, 1, 1, '5;5');
        $this->hotspotRow($both, $q, 2, 1, '25;25');
        $this->assertEquals(4.0, $this->fromDatabase($both, $q)['score']);
    }
}
