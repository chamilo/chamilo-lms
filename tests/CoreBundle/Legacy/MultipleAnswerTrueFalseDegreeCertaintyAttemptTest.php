<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Exercise;
use MultipleAnswerTrueFalseDegreeCertainty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The attempt lookups of the "degree of certainty" question type (exercise/MultipleAnswerTrueFalseDegreeCertainty.php):
 * previous attempt of the same user, attempt rows, correct option, number of questions of an attempt.
 */
final class MultipleAnswerTrueFalseDegreeCertaintyAttemptTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/exercise/exercise_show.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $this->conn->fetchOne("SELECT GET_LOCK('chamilo_test_resource_nodes', 300)");
        $_SERVER['HTTP_USER_AGENT'] = 'degcert_agent';
        $_SERVER['REQUEST_URI'] = '/degcert_uri';
        $admin = $this->getUser('admin');
        $course = $this->getCourse(1);
        ChamiloSession::write('_user', ['id' => $admin->getId()]);
        ChamiloSession::write('_real_cid', $course->getId());
        ChamiloSession::write('_cid', $course->getCode());
        ChamiloSession::write('_course', api_get_course_info($course->getCode()));
        ChamiloSession::write('sid', 0);
        ChamiloSession::erase('login_as');
        $container->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        Container::getEntityManager()->clear();
    }

    protected function tearDown(): void
    {
        $this->conn->fetchOne("SELECT RELEASE_LOCK('chamilo_test_resource_nodes')");
        parent::tearDown();
    }

    private function quiz(): int
    {
        $exercise = new Exercise();
        $exercise->updateTitle('degcert_quiz');
        $exercise->save();

        return (int) $exercise->getId();
    }

    private function question(): int
    {
        $this->conn->insert('c_quiz_question', ['question' => 'degcert_q', 'ponderation' => 1.0, 'position' => 0, 'type' => 1, 'level' => 0, 'mandatory' => 0, 'extra' => '']);

        return (int) $this->conn->lastInsertId();
    }

    private function exe(?int $quizId, string $date, string $status = '', int $userId = 1, int $courseId = 1): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => $userId, 'c_id' => $courseId, 'session_id' => null, 'exe_exo_id' => $quizId,
            'exe_date' => $date, 'score' => 0, 'max_score' => 0, 'user_ip' => '10.0.0.1', 'status' => $status,
            'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0, 'orig_lp_id' => 0,
            'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0, 'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(int $exeId, int $questionId, int $position, string $answer): void
    {
        $this->conn->insert('track_e_attempt', [
            'exe_id' => $exeId, 'user_id' => 1, 'question_id' => $questionId, 'answer' => $answer,
            'teacher_comment' => '', 'marks' => 0, 'position' => $position, 'tms' => '2020-01-01 10:00:00',
            'seconds_spent' => 0,
        ]);
    }

    public function testPreviousAttemptIsTheLatestEarlierCompletedAttemptOfTheSameUserExerciseAndCourse(): void
    {
        $quiz = $this->quiz();
        $otherQuiz = $this->quiz();
        $first = $this->exe($quiz, '2020-01-01 10:00:00');
        $second = $this->exe($quiz, '2020-02-01 10:00:00');
        $this->exe($quiz, '2020-02-15 10:00:00', 'incomplete');
        $this->exe($quiz, '2020-02-16 10:00:00', '', 2);
        $this->exe($quiz, '2020-02-17 10:00:00', '', 1, 2);
        $this->exe($otherQuiz, '2020-02-18 10:00:00');
        $current = $this->exe($quiz, '2020-03-01 10:00:00');
        $sameDate = $this->exe($quiz, '2020-03-01 10:00:00');
        $this->exe($quiz, '2020-04-01 10:00:00');

        self::assertSame($second, (int) MultipleAnswerTrueFalseDegreeCertainty::getPreviousAttemptId($current));
        self::assertSame($first, (int) MultipleAnswerTrueFalseDegreeCertainty::getPreviousAttemptId($second));
        self::assertSame(0, (int) MultipleAnswerTrueFalseDegreeCertainty::getPreviousAttemptId($first));
        self::assertNotSame($sameDate, (int) MultipleAnswerTrueFalseDegreeCertainty::getPreviousAttemptId($current));
        self::assertSame(0, (int) MultipleAnswerTrueFalseDegreeCertainty::getPreviousAttemptId(999999999));
    }

    public function testAttemptInfoFiltersByQuestionAndPositionWhenGiven(): void
    {
        $quiz = $this->quiz();
        $q1 = $this->question();
        $q2 = $this->question();
        $exe = $this->exe($quiz, '2020-01-01 10:00:00');
        $otherExe = $this->exe($quiz, '2020-01-02 10:00:00');
        $this->attempt($exe, $q1, 1, 'a1');
        $this->attempt($exe, $q1, 2, 'a2');
        $this->attempt($exe, $q2, 1, 'a3');
        $this->attempt($otherExe, $q1, 1, 'foreign');
        $this->attempt($exe, 0, 0, 'zero');

        $all = MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe);
        self::assertSame(['a1', 'a2', 'a3', 'zero'], array_column($all, 'answer'));

        // 0 is a valid question id and position: only a negative value means "any".
        self::assertSame(['zero'], array_column(MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe, 0), 'answer'));
        self::assertSame(['zero'], array_column(MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe, -1, 0), 'answer'));

        $byQuestion = MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe, $q1);
        self::assertSame(['a1', 'a2'], array_column($byQuestion, 'answer'));

        $byBoth = MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe, $q1, 2);
        self::assertCount(1, $byBoth);
        self::assertSame('a2', $byBoth[0]['answer']);
        self::assertSame($q1, (int) $byBoth[0]['question_id']);
        self::assertSame(2, (int) $byBoth[0]['position']);

        $byPosition = MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe, -1, 1);
        self::assertSame(['a1', 'a3'], array_column($byPosition, 'answer'));
        self::assertSame(['a1', 'a2'], array_column(MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo($exe, $q1, -1), 'answer'));

        self::assertSame([], MultipleAnswerTrueFalseDegreeCertainty::getExerciseAttemptInfo(999999999));
    }

    public function testCorrectAnswerOptionIdIsTheCorrectColumnOfThatAnswerOrZero(): void
    {
        $q = $this->question();
        $this->conn->insert('c_quiz_answer', ['question_id' => $q, 'answer' => 'degcert_a', 'correct' => 7, 'comment' => '', 'ponderation' => 0, 'position' => 1]);
        $answerId = (int) $this->conn->lastInsertId();

        self::assertSame(7, (int) MultipleAnswerTrueFalseDegreeCertainty::getCorrectAnswerOptionId($answerId));
        self::assertSame(0, (int) MultipleAnswerTrueFalseDegreeCertainty::getCorrectAnswerOptionId(999999999));
    }

    public function testNumberOfQuestionsOfAnAttemptCountsTheQuestionsOfItsExercise(): void
    {
        $quiz = $this->quiz();
        foreach ([1, 2] as $order) {
            $this->conn->insert('c_quiz_rel_question', ['quiz_id' => $quiz, 'question_id' => $this->question(), 'question_order' => $order]);
        }
        $exe = $this->exe($quiz, '2020-01-01 10:00:00');
        $noExercise = $this->exe(null, '2020-01-02 10:00:00');

        self::assertSame(2, MultipleAnswerTrueFalseDegreeCertainty::getNumberOfQuestionsForExeId($exe));
        self::assertSame(0, MultipleAnswerTrueFalseDegreeCertainty::getNumberOfQuestionsForExeId($noExercise));
        self::assertSame(0, MultipleAnswerTrueFalseDegreeCertainty::getNumberOfQuestionsForExeId(999999999));
    }
}
