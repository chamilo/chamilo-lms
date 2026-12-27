<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use ExerciseLib;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Every page that takes an exe_id from the request must first prove that the attempt belongs to the current course and
 * session (ExerciseLib::attemptBelongsToCourse).
 */
final class ExerciseAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;
    private int $courseId = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise_report.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $this->courseId = (int) $this->createCourse('ea_course')->getId();
    }

    private function session(): int
    {
        $this->conn->insert('session', [
            'title' => 'ea_session_'.(++$this->seq).'_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(int $courseId, ?int $quizId = null, ?int $sessionId = null): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'exe_exo_id' => $quizId,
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

    public function testAttemptOfAnotherCourseIsRejected(): void
    {
        $exe = $this->attempt($this->courseId);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId + 1));
    }

    /**
     * A coach must not open the attempts of another session of the same course, nor those of the base course.
     */
    public function testAttemptOfAnotherSessionIsRejected(): void
    {
        $sid = $this->session();
        $inSession = $this->attempt($this->courseId, null, $sid);
        $inBaseCourse = $this->attempt($this->courseId);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inSession, $this->courseId, $sid));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, $this->courseId, $this->session()));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, $this->courseId, 0));
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inBaseCourse, $this->courseId, 0));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inBaseCourse, $this->courseId, $sid));
    }

    /**
     * The report of the base course can list the attempts of every session, so the pages it opens must accept them.
     */
    public function testBaseCourseOpensSessionAttemptsOnlyWhenTheReportListsThem(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $exe = $this->attempt($this->courseId, null, $this->session());

        ChamiloSession::write('sid', 0);
        $settings->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'false');
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfListedAttempts()));

        $settings->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'true');
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfListedAttempts()));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, $this->courseId + 1, ExerciseLib::getSessionIdOfListedAttempts()));

        ChamiloSession::write('sid', $this->session());
        $this->assertFalse(
            ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfListedAttempts()),
            'inside a session the report lists only that session'
        );
    }

    /**
     * The teacher of the base course reads and corrects the listed attempts of a session, but the attempts are removed
     * or closed by the coach of the session, or by a platform admin.
     */
    public function testOnlyAPlatformAdminRemovesSessionAttemptsFromTheBaseCourse(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'true')
        ;
        $sid = $this->session();
        $inSession = $this->attempt($this->courseId, null, $sid);
        $inBaseCourse = $this->attempt($this->courseId, null);
        $canRemove = fn (int $exe): bool => ExerciseLib::attemptBelongsToCourse($exe, $this->courseId, ExerciseLib::getSessionIdOfManageableAttempts());

        $this->loginAs($this->createUser('ea_teacher', '', '', 'ROLE_TEACHER'));
        ChamiloSession::write('sid', 0);
        $this->assertNull(ExerciseLib::getSessionIdOfListedAttempts(), 'the teacher still opens the session attempts');
        $this->assertFalse($canRemove($inSession));
        $this->assertTrue($canRemove($inBaseCourse));
        ChamiloSession::write('sid', $sid);
        $this->assertTrue($canRemove($inSession), 'inside the session of the attempt');

        $this->loginAs($this->getUser('admin'));
        ChamiloSession::write('sid', 0);
        $this->assertTrue($canRemove($inSession));
    }

    private function loginAs(User $user): void
    {
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    /**
     * A learner of a session only may not open the base course, so the link must carry the session of the attempt.
     */
    public function testTheCorrectionEmailLinksToTheSessionOfTheAttempt(): void
    {
        $sid = $this->session();
        $exe = $this->attempt(1, $this->quiz(1), $sid);
        Container::$twig = self::getContainer()->get('twig');
        ChamiloSession::write('_user', api_get_user_info((int) $this->getUser('admin')->getId()));
        ChamiloSession::write('_course', api_get_course_info_by_id(1));
        ChamiloSession::write('_real_cid', 1);
        ChamiloSession::write('sid', 0);

        $message = ExerciseLib::getEmailContentForAttempt($exe)['message'];

        $this->assertStringContainsString('sid='.$sid, $message);
        $this->assertStringNotContainsString('sid=0', $message);
    }

    public function testExerciseOfAnotherCourseIsRejected(): void
    {
        $quiz = $this->quiz(2);

        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse($quiz, 1, 0));
        $this->assertTrue(ExerciseLib::exerciseBelongsToCourse($quiz, 2, 0));
    }

    public function testExerciseWithoutLinkOrSoftDeletedIsRejected(): void
    {
        $unlinked = $this->quiz(null);
        $deleted = $this->quiz(1, null, '2020-02-02 00:00:00');
        $live = $this->quiz(1);

        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse($unlinked, 1, 0));
        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse($deleted, 1, 0));
        $this->assertTrue(ExerciseLib::exerciseBelongsToCourse($live, 1, 0));
        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse(0, 1, 0));
        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse($live, 0, 0));
    }

    public function testSessionExerciseIsNotBaseCourseContentButBaseContentShowsInSessions(): void
    {
        $sid = $this->session();
        $other = $this->session();
        $base = $this->quiz(1);
        $inSession = $this->quiz(1, $sid);

        $this->assertTrue(ExerciseLib::exerciseBelongsToCourse($base, 1, $sid), 'base content is visible in a session');
        $this->assertTrue(ExerciseLib::exerciseBelongsToCourse($inSession, 1, $sid));
        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse($inSession, 1, 0), 'session content is not base content');
        $this->assertFalse(ExerciseLib::exerciseBelongsToCourse($inSession, 1, $other), 'nor content of another session');
    }

    public function testQuestionOfAnotherCourseIsRejected(): void
    {
        $question = $this->question(2);
        $unlinked = $this->question(null);

        $this->assertFalse(ExerciseLib::questionBelongsToCourse($question, 1, 0));
        $this->assertTrue(ExerciseLib::questionBelongsToCourse($question, 2, 0));
        $this->assertFalse(ExerciseLib::questionBelongsToCourse($unlinked, 1, 0));
        $this->assertFalse(ExerciseLib::questionBelongsToCourse(0, 1, 0));
    }

    public function testQuestionMustBeOneOfTheAttempt(): void
    {
        $quiz = $this->quiz(1);
        $given = $this->question(1);
        $notGiven = $this->question(1);
        $ofAnotherTest = $this->question(1);
        foreach ([$given, $notGiven] as $position => $question) {
            $this->conn->insert('c_quiz_rel_question', [
                'quiz_id' => $quiz,
                'question_id' => $question,
                'question_order' => $position + 1,
            ]);
        }

        // A random test gives only some of its questions: the solution of the others must stay hidden.
        $attempt = ['exe_exo_id' => $quiz, 'data_tracking' => $given.',999999'];
        $this->assertTrue(ExerciseLib::questionBelongsToAttempt($given, $attempt));
        $this->assertFalse(ExerciseLib::questionBelongsToAttempt($notGiven, $attempt));

        // An old attempt without its question list still shows its result, but only for the questions of its test.
        foreach (['', null] as $emptyTracking) {
            $oldAttempt = ['exe_exo_id' => $quiz, 'data_tracking' => $emptyTracking];
            $this->assertTrue(ExerciseLib::questionBelongsToAttempt($given, $oldAttempt));
            $this->assertFalse(ExerciseLib::questionBelongsToAttempt($ofAnotherTest, $oldAttempt));
            $this->assertFalse(ExerciseLib::questionBelongsToAttempt(0, $oldAttempt));
        }
    }

    public function testExportModeFlagCannotBeSetFromTheRequest(): void
    {
        // exercise_show.php used to trust export_type=all_results|result_pdf from the query string and skipped every
        // access check for it: reading any attempt needed no login at all.
        $_GET = ['action' => 'export', 'export_type' => 'all_results'];
        $_REQUEST = $_GET;

        try {
            $this->assertFalse(ExerciseLib::isInternalAttemptExport());
        } finally {
            $_GET = [];
            $_REQUEST = [];
        }
    }

    public function testGridFilterValuesCannotBreakOutOfTheQuotedContext(): void
    {
        // model.ajax.php getWhereClause() builds the results grid's $extra_where_conditions as
        // " <escapeField(col)> <op> '<escape_string(val)>' ": a value is quoted and a column name is reduced to
        // [A-Za-z0-9_.], so neither can close the quote or add SQL (audit: no injection found).
        $payload = "x' OR '1'='1' -- \\";
        $escaped = Database::escape_string($payload);
        $this->assertStringNotContainsString("x' OR", $escaped, 'the quote must be escaped');
        $fragment = "te.title = '".$escaped."'";
        $rows = $this->conn->fetchFirstColumn("SELECT te.title FROM (SELECT 'a' AS title) te WHERE 1 = 1 AND ".$fragment);
        $this->assertSame([], $rows, 'the payload is a literal that matches nothing, not extra SQL');
        $this->assertSame('te.exe_idOR1', Database::escapeField('te.exe_id OR 1; --'));
    }

    public function testTheResultsPageOnlyScoresTheOpenAttemptOfTheRequest(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/exercise_result.php');

        $this->assertStringContainsString("'incomplete' === \$attempt['status']", $source);
        $this->assertStringContainsString("(int) \$attempt['exe_user_id'] === (int) api_get_user_id()", $source);
        $this->assertStringContainsString('$objExercise->isAttemptOfRequest($attempt)', $source);
    }

    public function testAnAttemptIsSavedUnderARowLock(): void
    {
        foreach (['inc/ajax/exercise.ajax.php', 'exercise/exercise_result.php', 'exercise/exercise_submit_modal.php'] as $page) {
            $this->assertStringContainsString(
                'SELECT exe_id FROM track_e_exercises WHERE exe_id = ? FOR UPDATE',
                (string) file_get_contents(__DIR__.'/../../../public/main/'.$page),
                $page
            );
        }
    }

    public function testWritingAttemptsNeedsATeacherOrCoachOfTheCourse(): void
    {
        $report = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/exercise_report.php');
        $this->assertStringContainsString('check(tutor: true, coach: true, sessionCoach: true)', $report);
        $this->assertStringContainsString('!$exerciseTokenIsValid || !$canManageAttempts || $locked', $report);

        $ajax = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
        $this->assertStringContainsString("' AND te.exe_user_id IN ('.implode(',', \$followedUserIds ?: [0]).')'", $ajax);
    }
}
