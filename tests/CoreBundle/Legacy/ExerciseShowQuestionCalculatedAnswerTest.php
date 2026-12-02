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
 * ExerciseLib::showQuestion() for a CALCULATED_ANSWER question: when an attempt (global $exe_id) already stored an
 * answer for the question, that stored text is rendered (the student coming back to the question); otherwise one of
 * the question's variants is drawn at random and remembered in $_SESSION['calculatedAnswerId'][$questionId].
 * Fixtures start with "ca_".
 */
final class ExerciseShowQuestionCalculatedAnswerTest extends KernelTestCase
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
        $request = Request::create('/main/exercise/exercise_submit.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
        unset($_SESSION['calculatedAnswerId']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['exe_id'], $_SESSION['calculatedAnswerId']);
        parent::tearDown();
    }

    public function testAStoredAttemptAnswerIsRenderedInsteadOfTheQuestionVariant(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20', 'Variant two [ca_two]@@10:20']);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());
        $this->attempt($exeId, (int) $user->getId(), $questionId, 'Stored text [ca_stored]@@10:20');

        $html = $this->render($questionId, $exeId);

        $this->assertStringContainsString('Stored text', $html);
        $this->assertStringNotContainsString('Variant one', $html);
        $this->assertStringNotContainsString('Variant two', $html);
        $this->assertArrayNotHasKey('calculatedAnswerId', $_SESSION, 'no variant was drawn');
    }

    public function testWithoutAStoredAttemptAVariantIsDrawnAndRememberedInTheSession(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20', 'Variant two [ca_two]@@10:20']);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());

        $html = $this->render($questionId, $exeId);

        $drawn = $_SESSION['calculatedAnswerId'][$questionId] ?? null;
        $this->assertContains($drawn, [1, 2]);
        $this->assertStringContainsString([1 => 'Variant one', 2 => 'Variant two'][$drawn], $html);
        $this->assertStringNotContainsString('Stored text', $html);
    }

    public function testAnEmptyStoredAnswerFallsBackToADrawnVariant(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20']);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());
        $this->attempt($exeId, (int) $user->getId(), $questionId, '');

        $html = $this->render($questionId, $exeId);

        $this->assertSame(1, $_SESSION['calculatedAnswerId'][$questionId]);
        $this->assertStringContainsString('Variant one', $html);
    }

    public function testTheAttemptOfAnotherExerciseResultDoesNotLeak(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20']);
        $user = $this->createUser('ca_user');
        $mine = $this->exe((int) $user->getId());
        $other = $this->exe((int) $user->getId());
        $this->attempt($other, (int) $user->getId(), $questionId, 'Other attempt text [ca_other]@@10:20');

        $html = $this->render($questionId, $mine);

        $this->assertStringNotContainsString('Other attempt text', $html);
        $this->assertStringContainsString('Variant one', $html);
    }

    public function testTheAttemptOfAnotherQuestionDoesNotLeak(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20']);
        $otherQuestion = $this->question(['Variant of the other [ca_x]@@10:20']);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());
        $this->attempt($exeId, (int) $user->getId(), $otherQuestion, 'Other question text [ca_other]@@10:20');

        $html = $this->render($questionId, $exeId);

        $this->assertStringNotContainsString('Other question text', $html);
        $this->assertStringContainsString('Variant one', $html);
    }

    public function testTheStoredAnswerIsOnlyReadFromTheAttemptWithTheSameQuestionAndExeId(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20']);
        $otherQuestion = $this->question(['Variant of the other [ca_x]@@10:20']);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());
        $other = $this->exe((int) $user->getId());
        $this->attempt($other, (int) $user->getId(), $questionId, 'Wrong exe text [ca_w]@@10:20');
        $this->attempt($exeId, (int) $user->getId(), $otherQuestion, 'Wrong question text [ca_q]@@10:20');
        $this->attempt($exeId, (int) $user->getId(), $questionId, 'Right text [ca_r]@@10:20');

        $html = $this->render($questionId, $exeId);

        $this->assertStringContainsString('Right text', $html);
        $this->assertStringNotContainsString('Wrong exe text', $html);
        $this->assertStringNotContainsString('Wrong question text', $html);
    }

    public function testTheStoredAnswerIsRenderedWithEmptyInputsForTheBracketedParts(): void
    {
        $questionId = $this->question(['Variant one [ca_one]@@10:20']);
        $user = $this->createUser('ca_user');
        $exeId = $this->exe((int) $user->getId());
        $this->attempt($exeId, (int) $user->getId(), $questionId, 'Stored [ca_stored] text@@10:20');

        $html = $this->render($questionId, $exeId);

        $this->assertStringContainsString('name="choice['.$questionId.'][]"', $html);
        $this->assertStringNotContainsString('ca_stored', $html, 'the bracketed part is replaced by an input');
        $this->assertStringNotContainsString('@@', $html, 'the variables part is cut off');
    }

    // ---------------------------------------------------------------- helpers

    private function render(int $questionId, int $exeId): string
    {
        $GLOBALS['exe_id'] = $exeId;
        $exercise = new Exercise(1);
        $exercise->course_id = 1;
        $exercise->iId = 0;
        $exercise->course = api_get_course_info_by_id(1);
        ChamiloSession::write('_real_cid', 1);

        ob_start();

        try {
            $result = ExerciseLib::showQuestion($exercise, $questionId, false, 'learnpath', 1);
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $html.(string) $result;
    }

    /**
     * @param string[] $variants one c_quiz_answer row each
     */
    private function question(array $variants): int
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
        foreach ($variants as $position => $text) {
            $this->conn->insert('c_quiz_answer', [
                'question_id' => $questionId,
                'answer' => $text,
                'correct' => 0,
                'comment' => '',
                'ponderation' => 1,
                'position' => $position + 1,
            ]);
        }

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

    private function attempt(int $exeId, int $userId, int $questionId, string $answer): void
    {
        $this->conn->insert('track_e_attempt', [
            'exe_id' => $exeId,
            'user_id' => $userId,
            'question_id' => $questionId,
            'answer' => $answer,
            'teacher_comment' => '',
            'marks' => 0,
            'position' => 1,
            'tms' => '2020-01-01 10:00:00',
            'seconds_spent' => 0,
        ]);
    }
}
