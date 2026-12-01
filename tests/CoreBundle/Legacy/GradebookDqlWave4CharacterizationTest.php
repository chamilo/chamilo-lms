<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use AbstractLink;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Evaluation;
use Exercise;
use ExerciseLink;
use LearnpathLink;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\UuidV4;

/**
 * Pins the filters the generic gradebook loaders (AbstractLink::load(), Evaluation::load()) build, in
 * particular the "courses the user teaches or coaches" predicate, and the session / learning path scoping of
 * ExerciseLink, LearnpathLink and AbstractLink::getGradebookLinksFromItem(). Fixtures (prefix "gw_") are
 * prepared inserts on the demo courses 1/2.
 */
final class GradebookDqlWave4CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/gradebook/index.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $_GET = [];
        $_POST = [];
        ChamiloSession::write('_user', ['id' => 1, 'user_id' => 1]);
        ChamiloSession::write('sid', 0);
        Container::getEntityManager()->clear();
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        ChamiloSession::erase('sid');
        $_GET = [];
        $_POST = [];
        $this->resetCompletionCache();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    private function user(int $status = 5): int
    {
        $name = 'gw_user_'.(++$this->seq).'_'.substr(md5((string) microtime(true)), 0, 6);
        $this->conn->executeStatement(
            "INSERT INTO user (username, username_canonical, locale, password, timezone, email, email_canonical,
                locked, expired, credentials_expired, salt, roles, status, active, uuid, created_at, updated_at,
                firstname, lastname, official_code)
             VALUES (?, ?, 'en_US', 'x', 'UTC', ?, ?, 0, 0, 0, 'x', '[]', ?, 1, ?,
                '2001-01-01 00:00:00', '2001-01-01 00:00:00', 'F', 'L', ?)",
            [$name, $name, $name.'@example.com', $name.'@example.com', $status, UuidV4::v4()->toBinary(), 'GW'.$this->seq]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function subscribe(int $userId, int $courseId, int $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, status, relation_type, sort, user_course_cat, is_tutor, progress)
             VALUES (?, ?, ?, 0, 0, 0, 0, 0)',
            [$userId, $courseId, $status]
        );
    }

    private function session(): int
    {
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position)
             VALUES (?, 0, 0, 0, 1, 0, 0)',
            ['gw_session_'.(++$this->seq)]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function sessionRole(int $sessionId, int $courseId, int $userId, int $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$sessionId, $courseId, $userId, $status]
        );
    }

    private function cat(int $courseId, ?int $sessionId = null): int
    {
        $this->conn->insert('gradebook_category', [
            'title' => 'gw_cat_'.(++$this->seq),
            'description' => '',
            'user_id' => 1,
            'c_id' => $courseId,
            'parent_id' => null,
            'session_id' => $sessionId,
            'weight' => 100,
            'visible' => 1,
            'locked' => 0,
            'generate_certificates' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function evaluation(int $categoryId, int $courseId, int $visible = 1, int $locked = 0): int
    {
        $this->conn->insert('gradebook_evaluation', [
            'c_id' => $courseId,
            'category_id' => $categoryId,
            'title' => 'gw_eval_'.(++$this->seq),
            'description' => '',
            'created_at' => '2020-01-01 00:00:00',
            'weight' => 10,
            'max' => 20,
            'visible' => $visible,
            'type' => 'evaluation',
            'locked' => $locked,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function link(int $categoryId, int $courseId, int $visible = 1, int $type = 1, ?int $refNode = null): int
    {
        $this->conn->insert('gradebook_link', [
            'ref_id' => $refNode ?? 5, // an existing resource node, the table has a foreign key on it
            'c_id' => $courseId,
            'category_id' => $categoryId,
            'type' => $type,
            'created_at' => '2020-01-01 00:00:00',
            'weight' => 10,
            'visible' => $visible,
            'locked' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    /**
     * @param array<int, AbstractLink|Evaluation> $objects
     *
     * @return int[]
     */
    private function ids(array $objects): array
    {
        $ids = array_map(static fn ($o): int => (int) $o->get_id(), $objects);
        sort($ids);

        return $ids;
    }

    // ---------------------------------------------------------------- AbstractLink::load()

    public function testLinkLoadUserFilterIsTeacherOrSessionCoachAndCombinesWithTheOtherFilters(): void
    {
        $cat = $this->cat(1);
        $visibleTaught = $this->link($cat, 1);
        $hiddenTaught = $this->link($cat, 1, 0);
        $coached = $this->link($cat, 2);
        $teacher = $this->user(1);
        $this->subscribe($teacher, 1, 1);
        $learner = $this->user();
        $this->subscribe($learner, 1, 5);
        $coach = $this->user(1);
        $sessionId = $this->session();
        $this->sessionRole($sessionId, 2, $coach, 2);
        $sessionStudent = $this->user();
        $this->sessionRole($sessionId, 1, $sessionStudent, 0);
        $load = fn (?int $id, ?int $type, ?int $user, ?int $course, ?int $visible): array => $this->ids(
            AbstractLink::load($id, $type, null, $user, $course, $cat, $visible)
        );

        $this->assertSame([$visibleTaught, $hiddenTaught], $load(null, null, $teacher, null, null));
        $this->assertSame([$coached], $load(null, null, $coach, null, null), 'a coach of a session course');
        $this->assertSame([], $load(null, null, $learner, null, null), 'a learner teaches nothing');
        $this->assertSame([], $load(null, null, $sessionStudent, null, null), 'a session learner is not a coach');
        $this->assertSame([$hiddenTaught], $load(null, null, $teacher, null, 0));
        $this->assertSame([$visibleTaught, $hiddenTaught], $load(null, 1, $teacher, 1, null));
        $this->assertSame([], $load(null, 2, $teacher, null, null), 'another link type');
        $this->assertSame([], $load(null, null, $teacher, 2, null), 'the course filter is ANDed with the taught one');
        $this->assertSame([$coached], $load(null, null, $coach, 2, null));
        $this->assertSame([], $load(null, null, $coach, 1, null));
        $this->assertSame([$visibleTaught], $load($visibleTaught, null, $teacher, null, null));
        $this->assertSame([], $load($coached, null, $teacher, null, null));
        $this->assertSame([$visibleTaught, $hiddenTaught, $coached], $load(null, null, null, null, null));
        $this->assertSame([$visibleTaught, $hiddenTaught], $load(null, null, null, 1, null));
    }

    public function testLinkLoadByTypeAndLegacyRefIdResolvesTheResourceNode(): void
    {
        $node = (int) $this->conn->fetchOne('SELECT resource_node_id FROM c_quiz WHERE iid = 1');
        $cat = $this->cat(1);
        $quizLink = $this->link($cat, 1, 1, 1, $node);
        $this->link($cat, 1, 1, 1, 5);

        $this->assertSame([$quizLink], $this->ids(AbstractLink::load(null, 1, 1, null, null, $cat)));
        $this->assertSame([], AbstractLink::load(null, 1, 999999999, null, null, $cat), 'unknown legacy ref id');
        $this->assertSame([], AbstractLink::load(null, 2, 1, null, null, $cat), 'a type without that resource');
    }

    // ---------------------------------------------------------------- Evaluation::load()

    public function testEvaluationLoadUserFilterIsTeacherOrSessionCoachAndCombinesWithTheOtherFilters(): void
    {
        $cat = $this->cat(1);
        $taught = $this->evaluation($cat, 1);
        $hiddenTaught = $this->evaluation($cat, 1, 0);
        $lockedTaught = $this->evaluation($cat, 1, 1, 1);
        $coached = $this->evaluation($cat, 2);
        $teacher = $this->user(1);
        $this->subscribe($teacher, 1, 1);
        $learner = $this->user();
        $this->subscribe($learner, 1, 5);
        $coach = $this->user(1);
        $sessionId = $this->session();
        $this->sessionRole($sessionId, 2, $coach, 2);
        $sessionStudent = $this->user();
        $this->sessionRole($sessionId, 1, $sessionStudent, 0);
        $load = fn (?int $id, ?int $user, ?int $course, ?int $visible, ?int $locked): array => $this->ids(
            Evaluation::load($id, $user, $course, $cat, $visible, $locked)
        );

        $this->assertSame([$taught, $hiddenTaught, $lockedTaught], $load(null, $teacher, null, -1, -1));
        $this->assertSame([$coached], $load(null, $coach, null, -1, -1));
        $this->assertSame([], $load(null, $learner, null, -1, -1));
        $this->assertSame([], $load(null, $sessionStudent, null, -1, -1));
        $this->assertSame([$hiddenTaught], $load(null, $teacher, null, 0, -1));
        $this->assertSame([$lockedTaught], $load(null, $teacher, null, -1, 1));
        $this->assertSame([$taught, $hiddenTaught, $lockedTaught], $load(null, $teacher, 1, -1, -1));
        $this->assertSame([], $load(null, $teacher, 2, -1, -1));
        $this->assertSame([$coached], $load(null, $coach, 2, -1, -1));
        $this->assertSame([], $load(null, $coach, 1, -1, -1));
        $this->assertSame([$taught], $load($taught, $teacher, null, -1, -1));
        $this->assertSame([], $load($coached, $teacher, null, -1, -1));
        $this->assertSame([$taught, $hiddenTaught, $lockedTaught, $coached], $load(null, null, null, -1, -1));
        $this->assertSame([$taught, $lockedTaught, $coached], $load(null, null, null, 1, -1));
    }

    // ---------------------------------------------------------------- AbstractLink::getGradebookLinksFromItem()

    public function testGetGradebookLinksFromItemIsScopedByTypeCourseAndCategorySession(): void
    {
        $node = (int) $this->conn->fetchOne('SELECT resource_node_id FROM c_quiz WHERE iid = 1');
        $sessionId = $this->session();
        $baseLink = $this->link($this->cat(1), 1, 1, 1, $node);
        $sessionLink = $this->link($this->cat(1, $sessionId), 1, 1, 1, $node);
        $otherCourse = $this->link($this->cat(2), 2, 1, 1, $node);
        $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));

        $this->assertSame([$baseLink], $ids(AbstractLink::getGradebookLinksFromItem(1, 1, 1, 0)));
        $this->assertSame([$baseLink], $ids(AbstractLink::getGradebookLinksFromItem(1, 1, 1, null)));
        $this->assertSame([$sessionLink], $ids(AbstractLink::getGradebookLinksFromItem(1, 1, 1, $sessionId)));
        $this->assertSame([$otherCourse], $ids(AbstractLink::getGradebookLinksFromItem(1, 1, 2, 0)));
        $this->assertSame([], $ids(AbstractLink::getGradebookLinksFromItem(1, 2, 1, 0)), 'another link type');
        $this->assertSame([], $ids(AbstractLink::getGradebookLinksFromItem(1, 1, 1, $sessionId + 1000)));
        $this->assertSame([], AbstractLink::getGradebookLinksFromItem(0, 1, 1, 0));
        $this->assertSame([], AbstractLink::getGradebookLinksFromItem(999999999, 1, 1, 0));
        $row = AbstractLink::getGradebookLinksFromItem(1, 1, 1, 0)[0];
        $this->assertSame((string) $node, (string) $row['ref_id']);
        $this->assertArrayHasKey('category_id', $row);
    }

    // ---------------------------------------------------------------- LearnpathLink::calc_score()

    private function lp(): int
    {
        $this->conn->insert('c_lp', [
            'title' => 'gw_lp_'.(++$this->seq),
            'description' => '',
            'lp_type' => 1,
            'path' => '',
            'force_commit' => 0,
            'content_maker' => '',
            'content_license' => '',
            'js_lib' => '',
            'debug' => 0,
            'theme' => '',
            'author' => '',
            'prerequisite' => 0,
            'hide_toc_frame' => 0,
            'seriousgame_mode' => 0,
            'autolaunch' => 0,
            'max_attempts' => 0,
            'subscribe_users' => 0,
            'created_on' => '2020-01-01 00:00:00',
            'modified_on' => '2020-01-01 00:00:00',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function lpView(int $lpId, int $userId, int $courseId, ?int $sessionId, int $progress, int $viewCount = 1): void
    {
        $this->conn->insert('c_lp_view', [
            'lp_id' => $lpId,
            'user_id' => $userId,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'view_count' => $viewCount,
            'last_item' => 0,
            'progress' => $progress,
        ]);
    }

    private function lpLink(int $lpId, int $courseId = 1, int $sessionId = 0): LearnpathLink
    {
        $link = new LearnpathLink();
        $link->set_ref_id($lpId);
        $link->course_id = $courseId;
        $link->set_session_id($sessionId);

        return $link;
    }

    public function testLearnpathCalcScoreIsScopedByCourseLpSessionAndTakesTheLatestAttempt(): void
    {
        $lp = $this->lp();
        $other = $this->lp();
        $sessionId = $this->session();
        [$a, $b, $c] = [$this->user(), $this->user(), $this->user()];
        $this->lpView($lp, $a, 1, null, 40, 1);
        $this->lpView($lp, $a, 1, null, 60, 2);
        $this->lpView($lp, $a, 1, null, 50, 1);
        $this->lpView($lp, $b, 1, null, 20);
        $this->lpView($lp, $a, 1, $sessionId, 90);
        $this->lpView($lp, $c, 1, $sessionId, 10);
        $this->lpView($lp, $a, 2, null, 99);
        $this->lpView($other, $a, 1, null, 77);
        $d = $this->user();
        $this->lpView($lp, $d, 1, null, 10, 3);
        $this->lpView($lp, $d, 1, null, 30, 3);
        $base = $this->lpLink($lp);
        $inSession = $this->lpLink($lp, 1, $sessionId);

        $this->assertEquals([60, 100], $base->calc_score($a), 'the highest view_count is the latest attempt');
        $this->assertEquals([20, 100], $base->calc_score($b));
        $this->assertEquals([30, 100], $base->calc_score($d), 'same view_count: the highest iid is the latest');
        $this->assertNull($base->calc_score($c), 'only a session attempt: not counted in the base course');
        $this->assertNull($base->calc_score($this->user()));
        $this->assertEquals([90, 100], $inSession->calc_score($a));
        $this->assertEquals([10, 100], $inSession->calc_score($c));
        $this->assertNull($inSession->calc_score($b), 'a base-course attempt does not count inside a session');

        $this->assertEqualsWithDelta(1.1, $base->calc_score()[0], 0.0001);
        $this->assertSame(3, $base->calc_score()[1]);
        $this->assertEquals([60, 100], $base->calc_score(null, 'best'));
        $this->assertEqualsWithDelta(36.6667, $base->calc_score(null, 'average')[0], 0.001);
        $this->assertEquals([1.0, 2], $inSession->calc_score());
        $this->assertEquals([90, 100], $inSession->calc_score(null, 'best'));
        $this->assertEquals([50.0, 100], $inSession->calc_score(null, 'average'));
        $this->assertSame([null, null], $this->lpLink($this->lp())->calc_score());
        $this->assertSame([null, null], $this->lpLink($lp, 3)->calc_score());
    }

    // ---------------------------------------------------------------- ExerciseLink has_results() / calc_score()

    private function quiz(): int
    {
        $this->conn->insert('c_quiz', [
            'title' => 'gw_quiz_'.(++$this->seq),
            'description' => '',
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
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(
        int $quizId,
        int $userId,
        ?int $sessionId,
        float $score,
        float $max = 10.0,
        string $status = 'completed',
        int $lpId = 0,
        int $courseId = 1,
    ): int {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => $userId,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'exe_exo_id' => $quizId,
            'exe_date' => '2020-01-01 10:00:00',
            'score' => $score,
            'max_score' => $max,
            'user_ip' => '127.0.0.1',
            'status' => $status,
            'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00',
            'steps_counter' => 1,
            'orig_lp_id' => $lpId,
            'orig_lp_item_id' => 0,
            'exe_duration' => 1,
            'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function exerciseLink(int $quizId, int $courseId = 1, int $sessionId = 0): ExerciseLink
    {
        $link = new ExerciseLink();
        $link->set_ref_id($quizId);
        $link->course_id = $courseId;
        $link->set_session_id($sessionId);

        return $link;
    }

    private function resetCompletionCache(): void
    {
        $prop = new ReflectionProperty(ExerciseLink::class, 'completionTrackingIdsByCourse');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
    }

    public function testExerciseHasResultsIsScopedByCourseQuizAndSession(): void
    {
        $quiz = $this->quiz();
        $other = $this->quiz();
        $sessionId = $this->session();
        $user = $this->user();
        $this->assertFalse($this->exerciseLink($quiz)->has_results());

        $this->attempt($quiz, $user, $sessionId, 5.0);
        $this->assertFalse($this->exerciseLink($quiz)->has_results(), 'a session attempt is not a base-course one');
        $this->assertTrue($this->exerciseLink($quiz, 1, $sessionId)->has_results());
        $this->assertFalse($this->exerciseLink($other, 1, $sessionId)->has_results());
        $this->assertFalse($this->exerciseLink($quiz, 2, $sessionId)->has_results());

        $this->attempt($other, $user, null, 5.0);
        $this->assertTrue($this->exerciseLink($other)->has_results(), 'a NULL session is the base course');
        $this->assertFalse($this->exerciseLink($other, 1, $sessionId)->has_results());
        $this->assertFalse($this->exerciseLink($other, 2)->has_results());
    }

    public function testExerciseCalcScoreOfAQuizOutsideLearningPathsIsScopedBySession(): void
    {
        $quiz = $this->quiz();
        $sessionId = $this->session();
        [$a, $b, $c] = [$this->user(), $this->user(), $this->user()];
        $this->attempt($quiz, $a, null, 3.0);
        $this->attempt($quiz, $a, null, 8.0);
        $this->attempt($quiz, $b, null, 6.0);
        $this->attempt($quiz, $c, null, 9.0, 10.0, 'incomplete');
        $this->attempt($quiz, $a, null, 1.0, 10.0, 'completed', 99999);
        $this->attempt($quiz, $a, $sessionId, 2.0);
        $this->attempt($quiz, $c, $sessionId, 4.0);
        $this->attempt($quiz, $b, null, 7.0, 10.0, 'completed', 0, 2);
        $base = $this->exerciseLink($quiz);
        $inSession = $this->exerciseLink($quiz, 1, $sessionId);

        $one = $base->calc_score($a);
        $this->assertEquals(8.0, $one[0], 'the latest attempt (highest exe_id) is the first row');
        $this->assertEquals(10.0, $one[1]);
        $this->assertSame(2, $one[3], 'two completed standalone attempts in the base course');
        $this->assertEquals(6.0, $base->calc_score($b)[0]);
        $this->assertNull($base->calc_score($c), 'only an incomplete attempt');
        $this->assertEquals(2.0, $inSession->calc_score($a)[0]);
        $this->assertSame(1, $inSession->calc_score($a)[3]);
        $this->assertEquals(4.0, $inSession->calc_score($c)[0]);
        $this->assertNull($inSession->calc_score($b), 'a base-course attempt does not count inside a session');
        $this->assertNull($this->exerciseLink($quiz, 2)->calc_score($a), 'the quiz has no attempt in course 2 for a');
        $this->assertNull($this->exerciseLink($this->quiz())->calc_score($a));

        $all = $base->calc_score(null, 'best');
        $this->assertEquals(8.0, $all[0]);
        $this->assertEquals(10.0, $all[1]);
        $this->assertEquals([0.0, 10.0], array_map('floatval', $base->calc_score(null, 'average')), 'no student list');
        $base->setStudentList([['user_id' => $a], ['user_id' => $b]]);
        $this->assertEquals([7.0, 10.0], array_map('floatval', $base->calc_score(null, 'average')));
        $first = $base->calc_score();
        $this->assertEquals(6.0, $first[0], 'no student and no type: the single-student path takes the first row of everybody');
        $this->assertSame(3, $first[3], 'three completed standalone attempts of the base course');
        $this->assertEquals(4.0, $inSession->calc_score(null, 'best')[0]);
        $inSession->setStudentList([['user_id' => $a], ['user_id' => $c]]);
        $this->assertEquals([3.0, 10.0], array_map('floatval', $inSession->calc_score(null, 'average')));
    }

    public function testExerciseCalcScoreWithAConfiguredCompletionRuleReadsTheTrackedQuizzesBestFirst(): void
    {
        $fieldId = $this->conn->fetchOne("SELECT id FROM extra_field WHERE item_type = 2 AND variable = 'course_completion_rule'");
        if (false === $fieldId) {
            $this->conn->insert('extra_field', [
                'item_type' => 2, 'value_type' => 1, 'variable' => 'course_completion_rule', 'created_at' => '2020-01-01 00:00:00',
            ]);
            $fieldId = (int) $this->conn->lastInsertId();
        }
        $quiz = $this->quiz();
        $tracked = $this->quiz();
        $this->conn->insert('extra_field_values', [
            'field_id' => $fieldId,
            'item_id' => 1,
            'field_value' => json_encode([
                'version' => 1,
                'migration_complete' => true,
                'components' => [['type' => 'exercise', 'resource_id' => $quiz, 'tracking_resource_ids' => [$tracked]]],
            ]),
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-01 00:00:00',
        ]);
        $this->resetCompletionCache();
        $sessionId = $this->session();
        [$a, $b] = [$this->user(), $this->user()];
        $this->attempt($tracked, $a, null, 9.0, 10.0);
        $this->attempt($tracked, $a, null, 3.0, 10.0);
        $this->attempt($tracked, $a, null, 9.5, 10.0, 'incomplete');
        $this->attempt($tracked, $b, null, 5.0, 10.0);
        $this->attempt($tracked, $a, $sessionId, 1.0, 10.0);
        $this->attempt($quiz, $b, null, 10.0, 10.0);
        $e = $this->user();
        $this->attempt($tracked, $e, null, 5.0, 10.0);
        $this->attempt($tracked, $e, null, 10.0, 20.0);
        $link = $this->exerciseLink($quiz);
        $this->assertEquals(10.0, $link->calc_score($e)[0], 'equal ratios: the latest attempt comes first');

        $row = $link->calc_score($a);
        $this->assertEquals(9.0, $row[0], 'the best ratio comes first, not the latest attempt');
        $this->assertSame(2, $row[3], 'the incomplete attempt and the session one are not counted');
        $this->assertEquals(10.0, $link->calc_score($b)[0], 'the quiz itself counts with its tracked ids, best ratio first');
        $this->assertSame(2, $link->calc_score($b)[3]);
        $this->assertEquals(1.0, $this->exerciseLink($quiz, 1, $sessionId)->calc_score($a)[0]);
        $this->assertNull($this->exerciseLink($quiz, 1, $sessionId)->calc_score($b));
        $this->assertEquals(10.0, $link->calc_score(null, 'best')[0]);
        $this->resetCompletionCache();
    }

    public function testExerciseCalcScoreOfAQuizUsedInALearningPathFiltersOnTheLearningPathsAndTheExactSession(): void
    {
        $quiz = 1;
        $exercise = new Exercise(1);
        $exercise->read($quiz);
        if (!$exercise->exercise_was_added_in_lp) {
            $this->markTestSkipped('The demo quiz 1 is expected to be used in a learning path.');
        }
        $sessionId = $this->session();
        [$a, $b] = [$this->user(), $this->user()];
        $lpId = (int) $exercise->lpList[0]['lp_id'];
        $this->attempt($quiz, $a, $sessionId, 4.0, 10.0, 'completed', 0);
        $this->attempt($quiz, $a, $sessionId, 6.0, 10.0, 'completed', $lpId);
        $this->attempt($quiz, $a, $sessionId, 8.0, 10.0, 'completed', $lpId + 5000);
        $this->attempt($quiz, $a, $sessionId, 9.0, 10.0, 'incomplete', 0);
        $this->attempt($quiz, $b, null, 7.0, 10.0, 'completed', 0);
        $link = $this->exerciseLink($quiz, 1, $sessionId);

        $row = $link->calc_score($a);
        $this->assertSame(2, $row[3], 'orig_lp_id 0 or one of the learning paths of the quiz, completed only');
        $this->assertEquals(6.0, $row[0]);
        $this->assertNull($link->calc_score($b), 'a NULL session never matches session_id = :session');
        $this->assertNull($this->exerciseLink($quiz)->calc_score($b), 'the learning path branch compares session_id = 0 literally');
    }

    // ---------------------------------------------------------------- ExerciseLink for Hot Potatoes (3.x model)
    // Nothing to pin on old code: the legacy hot potatoes branch read track_e_hotpotatoes through c_document.path
    // and was dead. The rule is owner-decided: the best REVIEWED attempt, its score being the newest review.

    /**
     * @return array{0: int, 1: int} document iid and resource node id
     */
    private function hpDocument(
        int $courseId = 1,
        ?int $sessionId = null,
        bool $hotPotatoes = true,
        ?string $deletedAt = null,
        string $title = '',
    ): array {
        $n = ++$this->seq;
        $now = '2020-01-01 00:00:00';
        $typeId = (int) $this->conn->fetchOne("SELECT id FROM resource_type WHERE title = 'files'");
        $this->conn->executeStatement(
            'INSERT INTO resource_node (resource_type_id, creator_id, title, slug, level, path, created_at, updated_at, public, uuid)
             VALUES (?, 1, ?, ?, 1, ?, ?, ?, 0, ?)',
            [$typeId, 'gw_hp_node_'.$n, 'gw-hp-node-'.$n.'-'.uniqid(), 'gw-hp-node-'.$n.'-'.uniqid().'/', $now, $now, UuidV4::v4()->toBinary()]
        );
        $nodeId = (int) $this->conn->lastInsertId();
        $this->conn->insert('c_document', [
            'resource_node_id' => $nodeId,
            'title' => '' !== $title ? $title : 'gw_hp_'.$n,
            'comment' => '<p>gw comment</p>',
            'filetype' => 'file',
            'readonly' => 0,
            'template' => 0,
        ]);
        $docId = (int) $this->conn->lastInsertId();
        $this->conn->insert('resource_file', [
            'resource_node_id' => $nodeId,
            'title' => 'activity.zip',
            'mime_type' => 'application/zip',
            'original_name' => 'activity.zip',
            'size' => 10,
            'metadata' => $hotPotatoes ? json_encode(['chamilo_hotpotatoes' => ['entrypoints' => ['jquiz.htm']]]) : '[]',
            'updated_at' => $now,
            'created_at' => $now,
        ]);
        $this->conn->insert('resource_link', [
            'resource_node_id' => $nodeId,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'visibility' => 2,
            'display_order' => 0,
            'resource_type_group' => 0,
            'deleted_at' => $deletedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$docId, $nodeId];
    }

    /**
     * An attempt followed by one review per given score (the last one is the current score).
     */
    private function hpAttempt(
        int $docId,
        int $userId,
        array $reviews = [],
        bool $completed = true,
        int $sessionId = 0,
        int $courseId = 1,
    ): int {
        $this->conn->insert('hotpotatoes_attempt', [
            'document_id' => $docId,
            'entrypoint' => 'jquiz.htm',
            'user_id' => $userId,
            'course_id' => $courseId,
            'session_id' => $sessionId,
            'group_id' => 0,
            'started_at' => '2020-01-01 09:00:00',
            'completed_at' => $completed ? '2020-01-01 10:00:00' : null,
        ]);
        $attemptId = (int) $this->conn->lastInsertId();
        foreach ($reviews as $score) {
            $this->conn->insert('hotpotatoes_attempt_review', [
                'attempt_id' => $attemptId,
                'score_percent' => $score,
                'reviewed_by_user_id' => 1,
                'reviewed_at' => '2020-01-02 10:00:00',
            ]);
        }

        return $attemptId;
    }

    private function hpLink(int $docId, int $courseId = 1, int $sessionId = 0): ExerciseLink
    {
        $link = new ExerciseLink(1);
        $link->set_ref_id($docId);
        $link->course_id = $courseId;
        $link->set_session_id($sessionId);

        return $link;
    }

    /**
     * @return array{0: array, 1: array<string, int>}
     */
    private function hpScenario(): array
    {
        [$doc] = $this->hpDocument();
        [$doc2] = $this->hpDocument();
        $sessionId = $this->session();
        [$a, $b, $c, $d] = [$this->user(), $this->user(), $this->user(), $this->user()];
        $this->hpAttempt($doc, $a, [90, 40]);          // amended downwards: the current score is 40, not 90
        $this->hpAttempt($doc, $a, [70]);              // the best current score of a
        $this->hpAttempt($doc, $a, []);                // completed but never reviewed: no score
        $this->hpAttempt($doc, $b, [30, 60]);
        $this->hpAttempt($doc, $b, [], false);         // a started attempt
        $this->hpAttempt($doc, $c, []);                // only an unreviewed attempt
        $this->hpAttempt($doc, $d, [20]);
        $this->hpAttempt($doc, $a, [100], true, $sessionId);
        $this->hpAttempt($doc2, $a, [99]);             // another document
        $this->hpAttempt($doc, $b, [95], true, 0, 2);  // another course

        return [compact('doc', 'doc2', 'sessionId'), compact('a', 'b', 'c', 'd')];
    }

    public function testHotPotatoesCalcScoreOfOneStudentIsTheBestReviewedAttemptByItsNewestReview(): void
    {
        [$s, $u] = $this->hpScenario();
        $link = $this->hpLink($s['doc']);

        $row = $link->calc_score($u['a']);
        $this->assertSame(70, $row[0], 'the newest review of each attempt (40 and 70), then the highest');
        $this->assertSame(100, $row[1], 'a percentage: weight 100');
        $this->assertSame('2020-01-01 10:00:00', $row[2]);
        $this->assertSame(2, $row[3], 'the two reviewed attempts, not the unreviewed one');
        $this->assertSame(60, $link->calc_score($u['b'])[0], 'a started attempt and another course do not count');
        $this->assertNull($link->calc_score($u['c']), 'an unreviewed attempt gives no score');
        $this->assertSame(20, $link->calc_score($u['d'])[0]);
        $this->assertNull($link->calc_score($this->user()));
        $this->assertSame(100, $this->hpLink($s['doc'], 1, $s['sessionId'])->calc_score($u['a'])[0], 'the session attempt');
        $this->assertNull($this->hpLink($s['doc'], 1, $s['sessionId'])->calc_score($u['b']));
        $this->assertSame(99, $this->hpLink($s['doc2'])->calc_score($u['a'])[0]);
        $this->assertNull($this->hpLink($s['doc2'])->calc_score($u['b']));
        $this->assertSame(95, $this->hpLink($s['doc'], 2)->calc_score($u['b'])[0], 'the course of the link');
        $this->assertNull($this->hpLink($s['doc'], 2)->calc_score($u['a']));
    }

    public function testHotPotatoesCalcScoreOfAllStudentsFollowsTheQuizShapes(): void
    {
        [$s, $u] = $this->hpScenario();
        $link = $this->hpLink($s['doc']);

        $everybody = $link->calc_score();
        $this->assertSame(70, $everybody[0], 'no student and no type: the best row of everybody');
        $this->assertSame(4, $everybody[3], 'the reviewed attempts of everybody');
        $this->assertEquals([70, 100], $link->calc_score(null, 'best'));
        $this->assertEquals([60, 100], $link->calc_score($u['b'], 'best'), 'a student and a type: only that student');
        $this->assertEquals([0, 100], $link->calc_score(null, 'average'), 'no student list');
        $sum = $link->calc_score(null, 'sum');
        $this->assertEqualsWithDelta(1.5, $sum[0], 0.0001, 'sum of the ratios');
        $this->assertSame(3, $sum[1], 'students with a score');
        $this->assertEquals([2, 3], $link->calc_score($u['b'], 'ranking'), 'the ranking is not filtered by student');
        $link->setStudentList([['user_id' => $u['a']], ['user_id' => $u['b']], ['user_id' => $u['c']]]);
        $this->assertEquals([(70 + 60) / 3, 100], $link->calc_score(null, 'average'), 'unreviewed students count in the divisor');
        $this->assertEquals([70, 100], $link->calc_score(null, 'best'));
        $sum = $link->calc_score(null, 'sum');
        $this->assertEqualsWithDelta(1.3, $sum[0], 0.0001);
        $this->assertSame(2, $sum[1]);
        $link->setStudentList([['user_id' => $u['d']]]);
        $this->assertEquals([20, 100], $link->calc_score(null, 'best'), 'only the users of the student list');
        $this->assertNull($link->calc_score($u['a'], 'best'));
        $this->assertEquals([100, 100], $this->hpLink($s['doc'], 1, $s['sessionId'])->calc_score(null, 'best'));
    }

    public function testHotPotatoesHasResultsNeedsAReviewedAttemptInTheCourseAndSession(): void
    {
        [$s, $u] = $this->hpScenario();
        [$bare] = $this->hpDocument();
        $this->hpAttempt($bare, $u['a'], []);

        $this->assertTrue($this->hpLink($s['doc'])->has_results());
        $this->assertFalse($this->hpLink($bare)->has_results(), 'an unreviewed attempt is no result');
        $this->assertTrue($this->hpLink($s['doc'], 1, $s['sessionId'])->has_results());
        $this->assertFalse($this->hpLink($s['doc2'], 1, $s['sessionId'])->has_results());
        $this->assertTrue($this->hpLink($s['doc'], 2)->has_results());
        $this->assertFalse($this->hpLink($s['doc2'], 2)->has_results());
    }

    public function testHotPotatoesLinkListsTheHotPotatoesDocumentsOfTheCourseAndSession(): void
    {
        $sessionId = $this->session();
        [$zeta] = $this->hpDocument(1, null, true, null, 'gw_zz_hp_zeta');
        [$alpha] = $this->hpDocument(1, null, true, null, 'gw_zz_hp_alpha');
        [$sessionOnly] = $this->hpDocument(1, $sessionId, true, null, 'gw_zz_hp_session');
        $this->hpDocument(1, null, false, null, 'gw_zz_not_hp');
        $this->hpDocument(1, null, true, '2020-02-02 00:00:00', 'gw_zz_deleted');
        [$otherCourse] = $this->hpDocument(2, null, true, null, 'gw_zz_hp_course2');
        $mine = static fn (array $links): array => array_values(array_filter(
            $links,
            static fn (array $l): bool => str_starts_with($l[1], 'gw_zz_')
        ));

        $this->assertSame(
            [[$alpha, 'gw_zz_hp_alpha'], [$zeta, 'gw_zz_hp_zeta']],
            $mine($this->hpLink(0)->get_all_links()),
            'a hot potatoes link lists the active hot potatoes documents of the base course by title'
        );
        $this->assertSame(
            [[$alpha, 'gw_zz_hp_alpha'], [$sessionOnly, 'gw_zz_hp_session'], [$zeta, 'gw_zz_hp_zeta']],
            $mine($this->hpLink(0, 1, $sessionId)->get_all_links())
        );
        $this->assertSame([[$otherCourse, 'gw_zz_hp_course2']], $mine($this->hpLink(0, 2)->get_all_links()));
        $this->assertSame(
            [[$alpha, 'gw_zz_hp_alpha'], [$zeta, 'gw_zz_hp_zeta']],
            $mine($this->exerciseLink(0)->get_all_links(true)),
            'the exercise link asked for hot potatoes only'
        );
        foreach ($this->exerciseLink(0)->get_all_links() as $quiz) {
            $this->assertStringStartsNotWith('gw_zz_', $quiz[1], 'the quiz listing has no document');
        }
    }

    public function testHotPotatoesLinkResolvesItsDocumentAndTheGradebookResourceNode(): void
    {
        [$doc, $node] = $this->hpDocument(1, null, true, null, 'gw_hp_title');
        [$plain] = $this->hpDocument(1, null, false);
        $link = $this->hpLink($doc);

        $this->assertTrue($link->is_valid_link());
        $this->assertSame('gw_hp_title', $link->get_name());
        $this->assertSame('<p>gw comment</p>', $link->get_description());
        $this->assertFalse($this->hpLink($plain)->is_valid_link(), 'a document that is not a Hot Potatoes archive');
        $this->assertFalse($this->hpLink($this->quiz())->is_valid_link(), 'a quiz id is not a document');
        $this->assertSame(LINK_HOTPOTATOES, $link->get_type());

        $cat = $this->cat(1);
        $linkId = $this->link($cat, 1, 1, LINK_HOTPOTATOES, $node);
        $loaded = AbstractLink::load(null, LINK_HOTPOTATOES, $doc);
        $this->assertSame([$linkId], $this->ids($loaded), 'the type resolves a legacy document id to its resource node');
        $this->assertSame($doc, $loaded[0]->get_ref_id(), 'and the resource node back to the document iid');
        $this->assertInstanceOf(ExerciseLink::class, $loaded[0]);
        $this->assertSame($node, AbstractLink::getResourceNodeIdForLegacyRef(LINK_HOTPOTATOES, $doc));
    }
}
