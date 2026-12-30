<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use Event;
use ExerciseLib;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Exercise::read(), Question::read() and the attempt helpers do not scope by course, so every page taking an exe_id,
 * an exerciseId or a question id from the request must first prove it belongs to the current course (and session).
 * These tests pin the guards doing that (ExerciseLib::attemptBelongsToCourse, exerciseBelongsToCourse,
 * questionBelongsToCourse) and the flag that keeps exercise_show.php's login-free export mode out of requests.
 * Fixtures are raw prepared inserts on spare resource nodes, tags start with "ea_".
 */
final class ExerciseAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;
    private int $nextNode = 0;

    /**
     * @var int[]|null
     */
    private ?array $spare = null;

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
    }

    private function link(int $node, ?int $courseId, ?int $sessionId = null, ?string $deletedAt = null): void
    {
        if (null === $courseId) {
            return;
        }
        $now = '2020-01-01 00:00:00';
        $this->conn->insert('resource_link', [
            'resource_node_id' => $node,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'visibility' => 2,
            'display_order' => 0,
            'resource_type_group' => 1,
            'deleted_at' => $deletedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function node(): int
    {
        $this->spare ??= $this->conn->fetchFirstColumn(
            'SELECT id FROM resource_node WHERE id NOT IN (SELECT resource_node_id FROM c_quiz WHERE resource_node_id IS NOT NULL)'
            .' AND id NOT IN (SELECT resource_node_id FROM c_quiz_question WHERE resource_node_id IS NOT NULL)'
            .' AND id NOT IN (SELECT resource_node_id FROM resource_link WHERE resource_node_id IS NOT NULL) ORDER BY id DESC LIMIT 12'
        );
        $this->assertGreaterThan($this->nextNode, \count($this->spare), 'fixture needs spare resource nodes');

        return (int) $this->spare[$this->nextNode++];
    }

    private function quiz(?int $courseId, ?int $sessionId = null, ?string $deletedAt = null): int
    {
        $node = $this->node();
        $this->conn->insert('c_quiz', [
            'title' => 'ea_quiz_'.(++$this->seq),
            'type' => 1,
            'random' => 0,
            'random_answers' => 0,
            'results_disabled' => 0,
            'max_attempt' => 0,
            'feedback_type' => 0,
            'expired_time' => 0,
            'propagate_neg' => 0,
            'review_answers' => 0,
            'random_by_category' => 0,
            'display_category_name' => 0,
            'hide_question_title' => 0,
            'page_result_configuration' => '[]',
            'resource_node_id' => $node,
        ]);
        $id = (int) $this->conn->lastInsertId();
        $this->link($node, $courseId, $sessionId, $deletedAt);

        return $id;
    }

    private function question(?int $courseId): int
    {
        $node = $this->node();
        $this->conn->insert('c_quiz_question', [
            'question' => 'ea_question_'.(++$this->seq),
            'ponderation' => 1,
            'position' => 0,
            'type' => 1,
            'level' => 0,
            'mandatory' => 0,
            'resource_node_id' => $node,
        ]);
        $id = (int) $this->conn->lastInsertId();
        $this->link($node, $courseId);

        return $id;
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
        $exe = $this->attempt(2);

        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, 1), 'a teacher of course 1 must not reach it');
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, 2));
    }

    public function testAttemptUnknownEmptyOrNoCourseIsRejected(): void
    {
        $exe = $this->attempt(1);

        $this->assertFalse(ExerciseLib::attemptBelongsToCourse(999999999, 1));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse(0, 1));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, 0), 'no course context never matches');
    }

    public function testAttemptDefaultsToTheCurrentCourse(): void
    {
        // Earlier tests may leave a course in the legacy context: use the fixture course that is NOT the current one.
        $current = (int) api_get_course_int_id();
        $foreign = 1 === $current ? 2 : 1;
        $exe = $this->attempt($foreign);

        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe), 'an attempt of another course never matches the default');
    }

    public function testAttemptSessionParityWhenAsked(): void
    {
        $sid = $this->session();
        $other = $this->session();
        $quiz = $this->quiz(1);
        $inSession = $this->attempt(1, $quiz, $sid);
        $noSession = $this->attempt(1, $quiz, null);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inSession, 1, $sid));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, 1, $other), 'another session of the course');
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, 1, 0), 'base course context must not reach a session attempt');
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($noSession, 1, 0));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($noSession, 1, $sid), 'a session context must not reach a session-less attempt');
        // Not asked: course-only behaviour is unchanged for the other callers.
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inSession, 1));
    }

    /**
     * The report of the base course can list the attempts of every session, so the pages it opens must accept them.
     */
    public function testBaseCourseOpensSessionAttemptsOnlyWhenTheReportListsThem(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $sid = $this->session();
        $exe = $this->attempt(1, $this->quiz(1), $sid);

        ChamiloSession::write('sid', 0);
        $settings->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'false');
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, 1, ExerciseLib::getSessionIdOfListedAttempts()));

        $settings->updateSetting('exercise.show_exercise_session_attempts_in_base_course', 'true');
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, 1, ExerciseLib::getSessionIdOfListedAttempts()));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, 2, ExerciseLib::getSessionIdOfListedAttempts()));

        ChamiloSession::write('sid', $this->session());
        $this->assertFalse(
            ExerciseLib::attemptBelongsToCourse($exe, 1, ExerciseLib::getSessionIdOfListedAttempts()),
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
        $inSession = $this->attempt(1, $this->quiz(1), $sid);
        $inBaseCourse = $this->attempt(1, $this->quiz(1));
        $canRemove = static fn (int $exe): bool => ExerciseLib::attemptBelongsToCourse($exe, 1, ExerciseLib::getSessionIdOfManageableAttempts());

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

    public function testAttemptExerciseParityWhenAsked(): void
    {
        $quiz = $this->quiz(1);
        $otherQuiz = $this->quiz(1);
        $exe = $this->attempt(1, $quiz);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, 1, null, $quiz));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe, 1, null, $otherQuiz), 'attempt of another test of the same course');
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($exe, 1, 0, $quiz));
    }

    /**
     * admin.php is procedural (it cannot be included in a test), so pin the guard list at source level: every request
     * key that ends in a Question::read() must be in the list that goes through questionBelongsToCourse().
     */
    public function testAdminPageGuardsEveryQuestionIdKey(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/exercise/admin.php');
        $start = (int) strpos($source, '$requestedQuestionIds = [');
        $list = substr($source, $start, (int) strpos($source, '];', $start) - $start);

        foreach (['editQuestion', 'modifyQuestion', 'modifyAnswers', 'deleteQuestion', 'clone_question', 'mad_admin', 'hotspotadmin'] as $key) {
            $this->assertStringContainsString("['".$key."']", $list, $key.' reaches Question::read(), it must be guarded');
        }
    }

    public function testQuestionCategoryOfAnotherCourseIsRejected(): void
    {
        $node = $this->node();
        $this->conn->insert('c_quiz_question_category', [
            'title' => 'ea_cat_'.(++$this->seq),
            'description' => '',
            'resource_node_id' => $node,
        ]);
        $cat = (int) $this->conn->lastInsertId();
        $this->link($node, 2);

        $this->assertFalse(ExerciseLib::questionCategoryBelongsToCourse($cat, 1, 0), 'tests_category.php must not touch it from course 1');
        $this->assertTrue(ExerciseLib::questionCategoryBelongsToCourse($cat, 2, 0));
        $this->assertFalse(ExerciseLib::questionCategoryBelongsToCourse(0, 2, 0));
    }

    /**
     * The list pages are procedural: pin at source level that each state-changing action is behind the token and the
     * course check (these were plain GETs on unscoped ids).
     */
    public function testListPagesRequireTokenAndCourseScope(): void
    {
        $dir = __DIR__.'/../../../public/main/';
        $exercise = (string) file_get_contents($dir.'exercise/exercise.php');
        $this->assertStringContainsString("'exportqti2' !== \$action && !\$check", $exercise);
        $this->assertStringContainsString("get_existing_token('exercise')", $exercise);
        $this->assertStringContainsString('$category->getCourse()->getId() !== (int) $courseId', $exercise);

        $pool = (string) file_get_contents($dir.'exercise/question_pool.php');
        $this->assertStringContainsString('questionPoolSourceCourseIsAllowed', $pool);
        $this->assertStringContainsString('$changesData && !$exerciseTokenIsValid', $pool);

        foreach (['overview.php', 'exercise_submit.php'] as $entry) {
            $this->assertStringContainsString('exerciseBelongsToCourse', (string) file_get_contents($dir.'exercise/'.$entry), $entry.' starts a test: it must be one of the course');
        }
        foreach (['hotspot_actionscript.as.php', 'hotspot_actionscript_admin.as.php', 'hotspot_answers.as.php'] as $hotspot) {
            $this->assertStringContainsString('questionBelongsToCourse', (string) file_get_contents($dir.'exercise/'.$hotspot), $hotspot.' returns the hotspot solution');
        }
        $ajax = (string) file_get_contents($dir.'inc/ajax/exercise.ajax.php');
        // The update_exercise_list_order action (session_id guard) was removed: it wrote a table that no longer exists.
        $this->assertStringNotContainsString('update_exercise_list_order', $ajax);
        $this->assertStringContainsString("(int) \$track['exe_user_id'] !== (int) \$currentUserId", $ajax);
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

    /**
     * legacy-tools-01: save_exercise_by_now / exercise_result.php / exercise_submit_modal.php used to accept new
     * choices for an exe_id as soon as it belonged to the current user, with no check that it was still open. A
     * finished attempt (status no longer 'incomplete') must never be rewritten.
     */
    public function testAttemptCanBeSavedRequiresIncompleteStatus(): void
    {
        $finished = ['status' => '', 'exe_exo_id' => 10, 'c_id' => 1, 'session_id' => 0, 'exe_user_id' => 7, 'data_tracking' => '5,6'];
        $inProgress = ['status' => 'incomplete', 'exe_exo_id' => 10, 'c_id' => 1, 'session_id' => 0, 'exe_user_id' => 7, 'data_tracking' => '5,6'];

        $this->assertFalse(ExerciseLib::attemptCanBeSaved($finished, 10, 1, 0, 7), 'an already-submitted attempt must never be rewritten');
        $this->assertTrue(ExerciseLib::attemptCanBeSaved($inProgress, 10, 1, 0, 7));
        $this->assertFalse(ExerciseLib::attemptCanBeSaved([], 10, 1, 0, 7), 'an unknown attempt is rejected');
    }

    /**
     * legacy-tools-01 follow-up: the owner check must live inside attemptCanBeSaved() itself (not left to each
     * caller to remember), since exercise_result.php is also reached by a teacher legitimately viewing a
     * student's attempt -- that view must never be able to re-save/rescore someone else's attempt.
     */
    public function testAttemptCanBeSavedRequiresMatchingUser(): void
    {
        $attempt = ['status' => 'incomplete', 'exe_exo_id' => 10, 'c_id' => 1, 'session_id' => 0, 'exe_user_id' => 7, 'data_tracking' => '5,6'];

        $this->assertTrue(ExerciseLib::attemptCanBeSaved($attempt, 10, 1, 0, 7));
        $this->assertFalse(ExerciseLib::attemptCanBeSaved($attempt, 10, 1, 0, 8), 'a teacher viewing another user\'s attempt must not be able to resave it');
    }

    public function testAttemptCanBeSavedRequiresMatchingExerciseCourseAndSession(): void
    {
        $attempt = ['status' => 'incomplete', 'exe_exo_id' => 10, 'c_id' => 1, 'session_id' => 2, 'exe_user_id' => 7, 'data_tracking' => '5,6'];

        $this->assertTrue(ExerciseLib::attemptCanBeSaved($attempt, 10, 1, 2, 7));
        $this->assertFalse(ExerciseLib::attemptCanBeSaved($attempt, 99, 1, 2, 7), 'a different exercise held in session must not reach it');
        $this->assertFalse(ExerciseLib::attemptCanBeSaved($attempt, 10, 2, 2, 7), 'a different course must not reach it');
        $this->assertFalse(ExerciseLib::attemptCanBeSaved($attempt, 10, 1, 3, 7), 'a different session must not reach it');
    }

    public function testAttemptCanBeSavedRequiresQuestionsWithinDataTracking(): void
    {
        $attempt = ['status' => 'incomplete', 'exe_exo_id' => 10, 'c_id' => 1, 'session_id' => 0, 'exe_user_id' => 7, 'data_tracking' => '5,6'];

        $this->assertTrue(ExerciseLib::attemptCanBeSaved($attempt, 10, 1, 0, 7, [5, 6]));
        $this->assertFalse(ExerciseLib::attemptCanBeSaved($attempt, 10, 1, 0, 7, [5, 999]), 'a question id foreign to the attempt must be rejected');
    }

    /**
     * legacy-tools-01 follow-up: Event::updateEventExercise() must only write while the row is still
     * 'incomplete' AT THE MOMENT OF THE UPDATE, not merely when the caller last read it -- this is what
     * stops a concurrent request from re-opening/rescoring an attempt that another request just finalized.
     */
    public function testUpdateEventExerciseRefusesToReopenAFinishedAttempt(): void
    {
        $exe = $this->attempt(1);
        $this->conn->update('track_e_exercises', ['status' => ''], ['exe_id' => $exe]);

        $this->assertFalse(
            Event::updateEventExercise($exe, 10, 9.0, 10, 0, 0, 0, 0, 0, [], 'incomplete'),
            'a finished attempt must not be silently reopened by a late concurrent save'
        );

        $row = $this->conn->fetchAssociative('SELECT status, score FROM track_e_exercises WHERE exe_id = ?', [$exe]);
        $this->assertSame('', (string) $row['status'], 'status must stay finished');
        $this->assertEquals(0, $row['score'], 'score must not be overwritten');
    }

    public function testUpdateEventExerciseWritesWhileStillIncomplete(): void
    {
        $exe = $this->attempt(1);
        $this->conn->update('track_e_exercises', ['status' => 'incomplete'], ['exe_id' => $exe]);

        $this->assertTrue(Event::updateEventExercise($exe, 10, 9.0, 10, 0, 0, 0, 0, 0, [], 'incomplete'));

        $row = $this->conn->fetchAssociative('SELECT status, score FROM track_e_exercises WHERE exe_id = ?', [$exe]);
        $this->assertSame('incomplete', $row['status']);
        $this->assertEquals(9.0, $row['score']);
    }
}
