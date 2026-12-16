<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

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
 * ExerciseLib::showQuestion() for a CALCULATED_ANSWER question. The question is stored as
 * "wording with [#variable] and [=formula]@@@#variable:intervals::decimals;=formula:expression:tolerance:type:decimals:score;".
 *
 * The first time the student sees it, a value is drawn for each variable and saved as the attempt of the current
 * exercise result (global $exe_id), so the student keeps the same numbers on every page and the scoring knows them.
 * When the caller passes that attempt back ($user_choice, the student returning to the question), the stored numbers
 * and the student's previous values are shown again and nothing is drawn or saved. Fixtures start with "ca_".
 */
final class ExerciseShowQuestionCalculatedAnswerTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const DEFINITION = 'ca_sum of [#a] and [#b] is [=res]@@@#a:4-4::0;#b:6-6::0;=res:a+b:0:digit:0:1;';

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise_submit.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['exe_id']);
        parent::tearDown();
    }

    public function testTheFirstDisplayDrawsTheVariablesAndSavesThemAsTheAttempt(): void
    {
        $questionId = $this->question(self::DEFINITION);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());

        $html = $this->render($questionId, $exeId);

        $this->assertStringContainsString('ca_sum of 4 and 6 is', $html, 'each variable is drawn in its interval');
        $this->assertSame(1, substr_count($html, 'name="choice['.$questionId.'][]"'), 'one input per formula');
        $this->assertStringNotContainsString('@@@', $html, 'the encoded definition is never shown');

        $stored = $this->storedAnswers($exeId, $questionId);
        $this->assertCount(1, $stored, 'the drawn values are saved for this exercise result');
        $this->assertStringEndsWith('@@@#a:4;#b:6;=res:?:10:10:10:0;', $stored[0], 'variables, then the formula: unanswered, expected 10');
    }

    public function testReturningToTheQuestionShowsTheStoredValuesAndTheStudentAnswerWithoutSavingAgain(): void
    {
        $questionId = $this->question(self::DEFINITION);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());
        // Values outside the current intervals: they can only come from the attempt, not from a new draw.
        $attempt = 'wording@@@#a:7;#b:5;=res:11:12:12:12:0;';

        $html = $this->render($questionId, $exeId, [['answer' => $attempt]]);

        $this->assertStringContainsString('ca_sum of 7 and 5 is', $html);
        $this->assertMatchesRegularExpression('/name="choice\['.$questionId.'\]\[\]"[^>]*value="11"|value="11"[^>]*name="choice\['.$questionId.'\]\[\]"/', $html, 'the previous value is in the input');
        $this->assertSame([], $this->storedAnswers($exeId, $questionId), 'nothing is drawn or saved again');
    }

    public function testAnUnansweredFormulaIsShownAsAnEmptyInput(): void
    {
        $questionId = $this->question(self::DEFINITION);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());

        $html = $this->render($questionId, $exeId, [['answer' => 'wording@@@#a:7;#b:5;=res:?:12:12:12:0;']]);

        $this->assertStringNotContainsString('value="?"', $html, 'the "?" placeholder of the attempt is not shown to the student');
        $this->assertStringContainsString('ca_sum of 7 and 5 is', $html);
    }

    public function testTheTeacherPreviewShowsTheDefinitionWithoutInputsAndSavesNothing(): void
    {
        $questionId = $this->question(self::DEFINITION);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());

        $html = $this->render($questionId, $exeId, [], true);

        $this->assertStringNotContainsString('name="choice['.$questionId.'][]"', $html);
        $this->assertStringNotContainsString('@@@', $html);
        $this->assertSame([], $this->storedAnswers($exeId, $questionId));
    }

    // ---------------------------------------------------------------- helpers

    private function render(int $questionId, int $exeId, array $userChoice = [], bool $teacherPreview = false): string
    {
        $GLOBALS['exe_id'] = $exeId;
        $exercise = new Exercise(1);
        $exercise->course_id = 1;
        $exercise->iId = 0;
        $exercise->course = api_get_course_info_by_id(1);
        ChamiloSession::write('_real_cid', 1);

        ob_start();

        try {
            $result = ExerciseLib::showQuestion($exercise, $questionId, false, 'learnpath', 1, true, false, $userChoice, false, $teacherPreview);
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $html.(string) $result;
    }

    private function question(string $definition): int
    {
        $this->conn->insert('c_quiz_question', [
            'question' => 'ca_question',
            'ponderation' => 1,
            'position' => 0,
            'type' => CALCULATED_ANSWER,
            'level' => 0,
            'mandatory' => 0,
        ]);
        $questionId = (int) $this->conn->lastInsertId();
        $this->conn->insert('c_quiz_answer', [
            'question_id' => $questionId,
            'answer' => $definition,
            'correct' => 0,
            'comment' => '',
            'ponderation' => 1,
            'position' => 1,
        ]);

        return $questionId;
    }

    private function exe(int $userId): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => $userId,
            'c_id' => 1,
            'session_id' => null,
            'exe_exo_id' => null,
            'exe_date' => '2020-01-01 10:00:00',
            'score' => 0,
            'max_score' => 0,
            'user_ip' => '10.0.0.1',
            'status' => '',
            'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00',
            'steps_counter' => 0,
            'orig_lp_id' => 0,
            'orig_lp_item_id' => 0,
            'exe_duration' => 0,
            'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    /**
     * @return string[]
     */
    private function storedAnswers(int $exeId, int $questionId): array
    {
        return array_map('strval', $this->conn->fetchFirstColumn(
            'SELECT answer FROM track_e_attempt WHERE exe_id = ? AND question_id = ? ORDER BY id',
            [$exeId, $questionId]
        ));
    }
}
