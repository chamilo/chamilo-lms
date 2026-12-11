<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use ExerciseLib;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * ExerciseLib::countAttemptsAnsweringQuestion() / countAttemptsFailingQuestion(): the two counters of
 * exercise/question_stats.php. They count DISTINCT completed attempts (never the answer rows), of one test, one
 * question, one course and one session context, optionally restricted to some users.
 */
final class W25QuestionStatsAttemptCountTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $courseId;
    private int $otherCourseId;
    private int $sessionId;
    private int $userA;
    private int $userB;
    private int $quizId;
    private int $otherQuizId;
    private int $questionId;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());

        $this->courseId = (int) $this->createCourse('w25qs-course')->getId();
        $this->otherCourseId = (int) $this->createCourse('w25qs-other')->getId();
        $this->sessionId = (int) $this->createSession('w25qs-session')->getId();
        $this->userA = (int) $this->createUser('w25qs-a')->getId();
        $this->userB = (int) $this->createUser('w25qs-b')->getId();
        $conn = $this->getEntityManager()->getConnection();
        $this->quizId = $this->quiz($conn, 'w25 quiz');
        $this->otherQuizId = $this->quiz($conn, 'w25 other quiz');
        $this->questionId = $this->question($conn, 'w25 q', 2.0);
    }

    private function quiz($conn, string $title): int
    {
        $conn->insert('c_quiz', ['title' => $title, 'type' => 0, 'random' => 0, 'random_answers' => 0, 'results_disabled' => 0, 'max_attempt' => 0, 'feedback_type' => 0, 'expired_time' => 0, 'propagate_neg' => 0, 'review_answers' => 0, 'random_by_category' => 0, 'display_category_name' => 0, 'prevent_backwards' => 0, 'hide_question_number' => 0, 'hide_question_title' => 0, 'show_question_max_score' => 0, 'show_previous_button' => 0, 'hide_attempts_table' => 0, 'allow_question_feedback_reports' => 0, 'display_chart_degree_certainty' => 0, 'send_email_chart_degree_certainty' => 0, 'not_display_balance_percentage_categorie_question' => 0, 'display_chart_degree_certainty_category' => 0, 'gather_questions_categories' => 0, 'hide_question_type' => 0, 'page_result_configuration' => '[]']);

        return (int) $conn->lastInsertId();
    }

    private function question($conn, string $text, float $ponderation): int
    {
        $conn->insert('c_quiz_question', ['question' => $text, 'ponderation' => $ponderation, 'position' => 1, 'type' => 1, 'level' => 0, 'mandatory' => 0, 'extra' => '']);

        return (int) $conn->lastInsertId();
    }

    private function attempt(int $user, int $course, ?int $session, int $quiz, string $status = ''): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->insert('track_e_exercises', [
            'exe_user_id' => $user, 'c_id' => $course, 'session_id' => $session, 'exe_exo_id' => $quiz,
            'exe_date' => '2020-01-01 10:00:00', 'score' => 0, 'max_score' => 10, 'user_ip' => '10.0.0.1',
            'status' => $status, 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $conn->lastInsertId();
    }

    private function answer(int $exeId, int $user, int $question, float $marks): void
    {
        $this->getEntityManager()->getConnection()->insert('track_e_attempt', [
            'exe_id' => $exeId, 'user_id' => $user, 'question_id' => $question, 'answer' => '', 'teacher_comment' => '',
            'marks' => $marks, 'position' => 0, 'tms' => '2020-01-01 10:00:00', 'seconds_spent' => 0,
        ]);
    }

    public function testOnlyDistinctCompletedAttemptsOfTheTestInTheCourseAndSessionAreCounted(): void
    {
        $base = $this->attempt($this->userA, $this->courseId, null, $this->quizId);
        $baseZero = $this->attempt($this->userA, $this->courseId, null, $this->quizId, 'completed');
        $inSession = $this->attempt($this->userA, $this->courseId, $this->sessionId, $this->quizId);
        $incomplete = $this->attempt($this->userB, $this->courseId, null, $this->quizId, 'incomplete');
        $otherCourse = $this->attempt($this->userB, $this->otherCourseId, null, $this->quizId);
        $otherQuiz = $this->attempt($this->userB, $this->courseId, null, $this->otherQuizId);
        $noAnswer = $this->attempt($this->userB, $this->courseId, null, $this->quizId);
        $other = $this->questionId + 1000000;
        // One attempt with two answer rows for the same question: counted once.
        $this->answer($base, $this->userA, $this->questionId, 2.0);
        $this->answer($base, $this->userA, $this->questionId, 0.0);
        $this->answer($baseZero, $this->userA, $this->questionId, 1.0);
        $this->answer($inSession, $this->userA, $this->questionId, 2.0);
        $this->answer($incomplete, $this->userB, $this->questionId, 0.0);
        $this->answer($otherCourse, $this->userB, $this->questionId, 0.0);
        $this->answer($otherQuiz, $this->userB, $this->questionId, 0.0);
        $this->answer($noAnswer, $this->userB, $other, 0.0);

        $count = fn (int $session, array $users = []): int => ExerciseLib::countAttemptsAnsweringQuestion(
            $this->courseId,
            $this->quizId,
            $this->questionId,
            $session,
            $users
        );

        $this->assertSame(2, $count(0), 'NULL-session attempts, duplicates collapsed, incomplete excluded');
        $this->assertSame(1, $count($this->sessionId));
        $this->assertSame(2, $count(0, [$this->userA]), 'user filter keeps the two attempts of user A');
        $this->assertSame(0, $count(0, [$this->userB]), 'user B has only an incomplete attempt here');
        $this->assertSame(2, $count(0, [$this->userA, $this->userB]));
        $this->assertSame(0, $count(987654));
    }

    public function testFailingAttemptsAreThoseBelowTheFullScoreOfTheQuestion(): void
    {
        $full = $this->attempt($this->userA, $this->courseId, null, $this->quizId);
        $below = $this->attempt($this->userA, $this->courseId, null, $this->quizId);
        $twoRows = $this->attempt($this->userB, $this->courseId, null, $this->quizId);
        $sessionBelow = $this->attempt($this->userA, $this->courseId, $this->sessionId, $this->quizId);
        $incomplete = $this->attempt($this->userA, $this->courseId, null, $this->quizId, 'incomplete');
        $otherQuiz = $this->attempt($this->userA, $this->courseId, null, $this->otherQuizId);
        $this->answer($full, $this->userA, $this->questionId, 2.0);
        $this->answer($below, $this->userA, $this->questionId, 1.99);
        $this->answer($twoRows, $this->userB, $this->questionId, 0.0);
        $this->answer($twoRows, $this->userB, $this->questionId, 0.5);
        $this->answer($sessionBelow, $this->userA, $this->questionId, 0.0);
        $this->answer($incomplete, $this->userA, $this->questionId, 0.0);
        $this->answer($otherQuiz, $this->userA, $this->questionId, 0.0);

        $fail = fn (int $session, array $users = []): int => ExerciseLib::countAttemptsFailingQuestion(
            $this->courseId,
            $this->quizId,
            $this->questionId,
            $session,
            $users
        );

        $this->assertSame(2, $fail(0), 'below the score, the attempt with two failing rows counted once, full score excluded');
        $this->assertSame(1, $fail($this->sessionId));
        $this->assertSame(1, $fail(0, [$this->userA]));
        $this->assertSame(1, $fail(0, [$this->userB]));
        $this->assertSame(0, $fail(987654));
        $this->assertSame(0, ExerciseLib::countAttemptsFailingQuestion($this->courseId, $this->quizId, $this->questionId + 1000000, 0));
    }
}
