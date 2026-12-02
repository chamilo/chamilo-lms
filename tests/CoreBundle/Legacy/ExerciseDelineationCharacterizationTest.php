<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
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
 * Pins what Exercise::manage_answer() renders for a hotspot-with-delineation question read back from the database
 * (track_e_hotspot, answer id 1). Fixture titles start with "dl_".
 */
final class ExerciseDelineationCharacterizationTest extends KernelTestCase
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
        $this->conn->fetchOne("SELECT GET_LOCK('chamilo_test_resource_nodes', 300)");
        $_SERVER['HTTP_USER_AGENT'] = 'dl_agent';
        $_SERVER['REQUEST_URI'] = '/dl_uri';
        $admin = $this->getUser('admin');
        $this->setContext($admin, $this->getCourse(1));
        $container->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        unset($_SESSION['exerciseResultCoordinates'], $_SESSION['hotspot_coord'], $_SESSION['hotspot_dest']);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['exerciseResultCoordinates'], $_SESSION['hotspot_coord'], $_SESSION['hotspot_dest'], $_SESSION['hotspot_delineation_result']);
        $this->conn->fetchOne("SELECT RELEASE_LOCK('chamilo_test_resource_nodes')");
        parent::tearDown();
    }

    private function setContext(User $user, Course $course): void
    {
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        ChamiloSession::write('_real_cid', $course->getId());
        ChamiloSession::write('_cid', $course->getCode());
        ChamiloSession::write('_course', api_get_course_info($course->getCode()));
        ChamiloSession::write('sid', 0);
        ChamiloSession::erase('login_as');
    }

    /**
     * @return array{0: Exercise, 1: int, 2: int} the exercise, the question id and the attempt id
     */
    private function fixture(array $trackedRows): array
    {
        $exercise = new Exercise();
        $exercise->updateTitle('dl_quiz');
        $exercise->save();
        $quiz = (int) $exercise->getId();

        $this->conn->insert('c_quiz_question', ['question' => 'dl_q', 'ponderation' => 10.0, 'position' => 0, 'type' => HOT_SPOT_DELINEATION, 'level' => 0, 'mandatory' => 0, 'extra' => '']);
        $q = (int) $this->conn->lastInsertId();
        $this->conn->insert('c_quiz_rel_question', ['quiz_id' => $quiz, 'question_id' => $q, 'question_order' => 1]);
        $this->conn->insert('c_quiz_answer', [
            'question_id' => $q, 'answer' => 'dl_delineation', 'correct' => 0, 'comment' => 'dl_comment_1',
            'ponderation' => 10.0, 'position' => 1, 'hotspot_coordinates' => '10;10|90;20|80;90|20;80', 'hotspot_type' => 'delineation',
        ]);
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => $quiz,
            'exe_date' => '2020-01-01 10:00:00', 'score' => 0, 'max_score' => 10, 'user_ip' => '10.0.0.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);
        $exe = (int) $this->conn->lastInsertId();
        foreach ($trackedRows as $row) {
            $this->conn->insert('track_e_hotspot', $row + [
                'c_id' => 1, 'hotspot_user_id' => 1, 'hotspot_exe_id' => $exe, 'hotspot_question_id' => $q,
                'hotspot_answer_id' => 1, 'hotspot_correct' => 1, 'hotspot_coordinate' => '',
            ]);
        }

        $reread = new Exercise();
        $this->assertTrue($reread->read($quiz, true));

        return [$reread, $q, $exe];
    }

    /**
     * @return array<string, mixed> the overlap figures manage_answer() computes from the stored delineation
     */
    private function figures(Exercise $exercise, int $q, int $exe): array
    {
        set_error_handler(static fn (): bool => true);
        ob_start();

        try {
            $result = $exercise->manage_answer($exe, $q, null, 'exercise_show', [], false, true, true, 0, [], true, false, true);
        } finally {
            $output = (string) ob_get_clean();
            restore_error_handler();
        }
        $this->assertIsArray($result);
        $this->assertSame('', $output, 'nothing is echoed for a delineation read back in the result page');

        return [
            'overlap' => (int) $result['extra']['final_overlap'],
            'missing' => (int) $result['extra']['final_missing'],
            'excess' => (int) $result['extra']['final_excess'],
            'overlap_color' => $result['extra']['overlap_color'],
            'missing_color' => $result['extra']['missing_color'],
            'excess_color' => $result['extra']['excess_color'],
        ];
    }

    public function testTheStoredDelineationIsComparedWithTheAnswerPolygon(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/90;20/80;90/20;80']]);

        $this->assertSame(
            ['overlap' => 100, 'missing' => 0, 'excess' => 0, 'overlap_color' => true, 'missing_color' => true, 'excess_color' => true],
            $this->figures($e, $q, $exe),
            'the same polygon as the answer overlaps it entirely'
        );
    }

    public function testAPartialDelineationOnlyCoversPartOfTheAnswer(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/50;20/40;50/20;40']]);

        $figures = $this->figures($e, $q, $exe);
        $this->assertSame(19, $figures['overlap']);
        $this->assertSame(81, $figures['missing']);
        $this->assertSame(0, $figures['excess']);
    }

    public function testTheStoredCoordinatesAreRoundedToWholePixelsBeforeTheComparison(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10.4;9.6/89.6;20.4/80;90.2/20;80']]);

        $figures = $this->figures($e, $q, $exe);
        $this->assertSame(100, $figures['overlap']);
        $this->assertSame(0, $figures['missing']);
    }

    public function testADelineationOutsideTheAnswerOverlapsNothing(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '200;200/300;210/290;300/210;290']]);

        $this->assertSame(
            ['overlap' => 0, 'missing' => 100, 'excess' => 100, 'overlap_color' => true, 'missing_color' => 0, 'excess_color' => 0],
            $this->figures($e, $q, $exe)
        );
    }

    public function testAnAttemptWithoutStoredDelineationOverlapsNothing(): void
    {
        [$e, $q, $exe] = $this->fixture([]);

        $figures = $this->figures($e, $q, $exe);
        $this->assertSame(0, $figures['overlap']);
        $this->assertSame(100, $figures['missing']);
    }

    public function testOnlyTheRowOfTheDelineationAnswerOfThisAttemptAndQuestionIsRead(): void
    {
        [$e, $q, $exe] = $this->fixture([
            ['hotspot_answer_id' => 2, 'hotspot_coordinate' => '10;10/90;20/80;90/20;80'],
            ['hotspot_exe_id' => $this->otherAttempt(), 'hotspot_coordinate' => '10;10/90;20/80;90/20;80'],
            ['hotspot_question_id' => 2000000000, 'hotspot_coordinate' => '10;10/90;20/80;90/20;80'],
        ]);

        $figures = $this->figures($e, $q, $exe);
        $this->assertSame(0, $figures['overlap'], 'the rows of another answer, attempt or question are ignored');
        $this->assertSame(100, $figures['missing']);
    }

    public function testTheFirstStoredRowWinsWhenTheDelineationWasSavedTwice(): void
    {
        [$e, $q, $exe] = $this->fixture([
            ['hotspot_coordinate' => '10;10/90;20/80;90/20;80'],
            ['hotspot_coordinate' => '200;200/300;210/290;300/210;290'],
        ]);

        $this->assertSame(100, $this->figures($e, $q, $exe)['overlap']);
    }

    private function otherAttempt(): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => null,
            'exe_date' => '2020-01-01 10:00:00', 'score' => 0, 'max_score' => 10, 'user_ip' => '10.0.0.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }
}
