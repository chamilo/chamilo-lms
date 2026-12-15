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
            'thresholds' => [$result['extra']['threadhold1'], $result['extra']['threadhold2'], $result['extra']['threadhold3']],
            'score' => $result['score'],
        ];
    }

    public function testTheStoredDelineationIsComparedWithTheAnswerPolygon(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/90;20/80;90/20;80']]);

        $this->assertSame(
            ['overlap' => 100, 'missing' => 0, 'excess' => 0],
            array_intersect_key($this->figures($e, $q, $exe), ['overlap' => 1, 'missing' => 1, 'excess' => 1]),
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
            ['overlap' => 0, 'missing' => 100, 'excess' => 100],
            array_intersect_key($this->figures($e, $q, $exe), ['overlap' => 1, 'missing' => 1, 'excess' => 1])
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

    private function setThresholds(int $q, ?string $destination): void
    {
        $this->conn->update('c_quiz_rel_question', ['destination' => $destination], ['question_id' => $q]);
        self::getContainer()->get('doctrine')->getManager()->clear(); // the ORM must read the new JSON
    }

    private function thresholdsJson(int $overlap, int $excess, int $missing): string
    {
        return json_encode(['thresholds' => ['1' => ['minOverlap' => $overlap, 'maxExcess' => $excess, 'maxMissing' => $missing]]]);
    }

    // A polygon covering the whole image: it contains the answer and goes far beyond it.
    private const BIG = '0;0/100;0/100;100/0;100';

    public function testWithoutThresholdsThereIsNoVerdictAndNoColour(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/50;20/40;50/20;40']]);

        $figures = $this->figures($e, $q, $exe);

        $this->assertSame([null, null, null], $figures['thresholds'], 'unset thresholds are null, not 0');
        $this->assertEmpty($figures['overlap_color']);
        $this->assertEmpty($figures['missing_color']);
        $this->assertEmpty($figures['excess_color']);
        $this->assertSame(19, $figures['overlap'], 'the figures are still computed');
    }

    public function testAScenarioWithoutThresholdsIsNotThresholds(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/90;20/80;90/20;80']]);
        $this->setThresholds($q, '{"success":{"type":"","url":""},"failure":{"type":"repeat","url":""}}');

        $this->assertSame([null, null, null], $this->figures($e, $q, $exe)['thresholds']);
    }

    public function testAnIncompleteThresholdSetIsNotSet(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/90;20/80;90/20;80']]);
        $this->setThresholds($q, '{"thresholds":{"1":{"minOverlap":60,"maxExcess":20}}}');

        $this->assertSame([null, null, null], $this->figures($e, $q, $exe)['thresholds']);
    }

    public function testAPassingAttemptIsGreenOnTheThreeMeasures(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/90;20/80;90/20;80']]);
        $this->setThresholds($q, $this->thresholdsJson(60, 20, 30));

        $figures = $this->figures($e, $q, $exe);

        $this->assertSame([60, 20, 30], $figures['thresholds']);
        $this->assertTrue($figures['overlap_color']);
        $this->assertTrue($figures['excess_color']);
        $this->assertTrue($figures['missing_color']);
    }

    public function testTheOverlapMinimumIsInclusive(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/50;20/40;50/20;40']]); // overlap 19, missing 81, excess 0
        $this->setThresholds($q, $this->thresholdsJson(19, 100, 100));
        $this->assertTrue($this->figures($e, $q, $exe)['overlap_color'], '19 >= 19');

        $this->setThresholds($q, $this->thresholdsJson(20, 100, 100));
        $figures = $this->figures($e, $q, $exe);
        $this->assertEmpty($figures['overlap_color'], '19 < 20 fails the overlap only');
        $this->assertTrue($figures['excess_color']);
        $this->assertTrue($figures['missing_color']);
    }

    public function testTheMissingMaximumIsInclusive(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/50;20/40;50/20;40']]);
        $this->setThresholds($q, $this->thresholdsJson(0, 100, 81));
        $this->assertTrue($this->figures($e, $q, $exe)['missing_color'], '81 <= 81');

        $this->setThresholds($q, $this->thresholdsJson(0, 100, 80));
        $figures = $this->figures($e, $q, $exe);
        $this->assertEmpty($figures['missing_color'], '81 > 80 fails the missing area only');
        $this->assertTrue($figures['overlap_color']);
        $this->assertTrue($figures['excess_color']);
    }

    public function testTheExcessMaximumIsInclusive(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => self::BIG]]);
        $excess = $this->figures($e, $q, $exe)['excess'];
        $this->assertGreaterThan(0, $excess, 'the whole image goes beyond the answer');

        $this->setThresholds($q, $this->thresholdsJson(0, $excess, 100));
        $this->assertTrue($this->figures($e, $q, $exe)['excess_color'], 'excess <= maximum');

        $this->setThresholds($q, $this->thresholdsJson(0, $excess - 1, 100));
        $figures = $this->figures($e, $q, $exe);
        $this->assertEmpty($figures['excess_color'], 'excess > maximum fails the excess only');
        $this->assertTrue($figures['overlap_color']);
        $this->assertTrue($figures['missing_color']);
    }

    public function testZeroIsAValidThreshold(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '10;10/90;20/80;90/20;80']]);
        $this->setThresholds($q, $this->thresholdsJson(0, 0, 0));

        $figures = $this->figures($e, $q, $exe);

        $this->assertSame([0, 0, 0], $figures['thresholds'], 'a typed 0 is stored and read, not treated as not set');
        $this->assertTrue($figures['excess_color'], 'a perfect delineation has no excess nor missing area');
    }

    public function testTheNumericScoreDoesNotDependOnTheVerdict(): void
    {
        [$e, $q, $exe] = $this->fixture([['hotspot_coordinate' => '200;200/300;210/290;300/210;290']]);
        $unset = $this->figures($e, $q, $exe)['score'];

        $this->setThresholds($q, $this->thresholdsJson(100, 0, 0));
        $failing = $this->figures($e, $q, $exe)['score'];

        $this->setThresholds($q, $this->thresholdsJson(0, 100, 100));
        $passing = $this->figures($e, $q, $exe)['score'];

        $this->assertSame($unset, $failing);
        $this->assertSame($unset, $passing);
    }

    /**
     * Runs the learner's own attempt (polygon kept in the session, nothing read back from the database) and returns
     * what is echoed: the feedback table and the verdict.
     */
    private function liveFeedback(Exercise $exercise, int $q, int $exe, string $polygon): string
    {
        $_SESSION['exerciseResultCoordinates'][$q] = $polygon;
        set_error_handler(static fn (): bool => true);
        ob_start();

        try {
            $exercise->manage_answer($exe, $q, [1 => 1], 'exercise_result', [$q => $polygon], false, false, true, 0, [], true, false, true);
        } finally {
            $output = (string) ob_get_clean();
            restore_error_handler();
        }

        return $output;
    }

    public function testTheLiveFeedbackSaysAcceptableOnlyWhenTheThreeThresholdsAreMet(): void
    {
        [$e, $q, $exe] = $this->fixture([]);
        $partial = '10;10/50;20/40;50/20;40'; // overlap 19, missing 81, excess 0

        $this->setThresholds($q, $this->thresholdsJson(19, 0, 81));
        $out = $this->liveFeedback($e, $q, $exe, $partial);
        $this->assertStringContainsString(get_lang('Acceptable'), $out);
        $this->assertSame(3, substr_count($out, 'text-success'), 'each measure that meets its threshold is green');
        $this->assertSame(0, substr_count($out, 'text-error'));

        // Each measure is judged on its own: failing only one turns only that one red.
        foreach ([[20, 0, 81], [19, 0, 80]] as [$o, $x, $m]) {
            $this->setThresholds($q, $this->thresholdsJson($o, $x, $m));
            $out = $this->liveFeedback($e, $q, $exe, $partial);
            $this->assertSame(2, substr_count($out, 'text-success'));
            $this->assertSame(1, substr_count($out, 'text-error'));
        }
        $this->setThresholds($q, $this->thresholdsJson(0, 99, 100));
        $out = $this->liveFeedback($e, $q, $exe, self::BIG);
        $this->assertSame(1, substr_count($out, 'text-error'), 'only the excess is red');
        $this->setThresholds($q, $this->thresholdsJson(19, 0, 81));

        foreach ([[20, 0, 81], [19, 0, 80]] as [$o, $x, $m]) {
            $this->setThresholds($q, $this->thresholdsJson($o, $x, $m));
            $out = $this->liveFeedback($e, $q, $exe, $partial);
            $this->assertStringContainsString(get_lang('Unacceptable'), $out, "overlap >= $o, missing <= $m must fail");
        }

        $this->setThresholds($q, $this->thresholdsJson(0, 0, 100));
        $this->assertStringContainsString(get_lang('Acceptable'), $this->liveFeedback($e, $q, $exe, $partial));
        $this->setThresholds($q, $this->thresholdsJson(0, 99, 100));
        $out = $this->liveFeedback($e, $q, $exe, self::BIG);
        $this->assertStringContainsString(get_lang('Unacceptable'), $out, 'an excess above the maximum fails');
    }

    public function testTheLiveFeedbackShowsNoVerdictWithoutThresholds(): void
    {
        [$e, $q, $exe] = $this->fixture([]);

        $out = $this->liveFeedback($e, $q, $exe, '10;10/50;20/40;50/20;40');

        $this->assertStringNotContainsString(get_lang('Acceptable'), $out);
        $this->assertStringNotContainsString(get_lang('Unacceptable'), $out);
        $this->assertStringNotContainsString('text-success', $out);
        $this->assertStringNotContainsString('text-error', $out);
        $this->assertStringContainsString('19', $out, 'the figures are still shown');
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
