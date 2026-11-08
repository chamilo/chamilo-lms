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
        $exe = $this->attempt(1);

        // No course in the legacy context: the default course id is 0 and nothing matches.
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('_cid');
        ChamiloSession::erase('_course');
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($exe));
    }

    /**
     * A coach must not open the attempts of another session of the same course, nor those of the base course.
     */
    public function testAttemptOfAnotherSessionIsRejected(): void
    {
        $sid = $this->session();
        $inSession = $this->attempt(1, null, $sid);
        $inBaseCourse = $this->attempt(1);

        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inSession, 1, $sid));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, 1, $this->session()));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inSession, 1, 0));
        $this->assertTrue(ExerciseLib::attemptBelongsToCourse($inBaseCourse, 1, 0));
        $this->assertFalse(ExerciseLib::attemptBelongsToCourse($inBaseCourse, 1, $sid));
    }

    /**
     * The report of the base course can list the attempts of every session, so the pages it opens must accept them.
     */
    public function testBaseCourseOpensSessionAttemptsOnlyWhenTheReportListsThem(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $exe = $this->attempt(1, null, $this->session());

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

        $category = (string) file_get_contents($dir.'exercise/category.php');
        $this->assertMatchesRegularExpression("/case 'delete':\\s+[^\\n]*\\n\\s+if \\(!\\\$check \\|\\| !\\\$categoryInCourse/", $category);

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
        $this->assertStringContainsString("\$session_id === (int) api_get_session_id()", $ajax);
        $this->assertStringContainsString("(int) \$track['exe_user_id'] !== (int) \$currentUserId", $ajax);

        $tests = (string) file_get_contents($dir.'exercise/tests_category.php');
        $this->assertStringContainsString("check_token('request', null, 'exercise')", $tests);
        $this->assertStringContainsString('questionCategoryBelongsToCourse', $tests);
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
