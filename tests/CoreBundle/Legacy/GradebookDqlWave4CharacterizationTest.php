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
}
