<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

/**
 * The three queries of tracking/exams.php, extracted into Tracking::getQuizToolVisibility,
 * countExerciseAttempts and getBestExerciseAttempt.
 */
final class W4cExamsReportQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request([], [], [], [], [], [], '{}');
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function tool(int $courseId, ?int $nodeId, ?int $sessionId = null, string $title = 'quiz'): void
    {
        $this->conn()->insert('c_tool', [
            'c_id' => $courseId, 'tool_id' => 1, 'title' => $title, 'position' => 1,
            'resource_node_id' => $nodeId, 'session_id' => $sessionId,
        ]);
    }

    private function link(int $nodeId, int $courseId, int $visibility, array $extra = []): void
    {
        $this->conn()->insert('resource_link', array_merge([
            'resource_node_id' => $nodeId, 'c_id' => $courseId, 'visibility' => $visibility, 'display_order' => 0,
            'resource_type_group' => 0, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        ], $extra));
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int} course id, its node, another node, session id
     */
    private function fixture(string $name): array
    {
        $course = $this->createCourse($name);
        $other = $this->createCourse($name.'-other');
        $session = (int) $this->createSession($name.'-s')->getId();
        $this->conn()->executeStatement('DELETE FROM c_tool WHERE c_id = ?', [$course->getId()]);

        return [(int) $course->getId(), (int) $course->getResourceNode()->getId(), (int) $other->getResourceNode()->getId(), $session];
    }

    public function testNoQuizToolMeansNoVisibilityAndAToolWithoutLinkIsPublished(): void
    {
        [$course, $node] = $this->fixture('w4c-vis-a');

        self::assertNull(Tracking::getQuizToolVisibility($course, 0, false));
        $this->tool($course, null, null, 'forum');
        self::assertNull(Tracking::getQuizToolVisibility($course, 0, false), 'only the quiz tool counts');
        $this->tool($course, $node);
        self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, Tracking::getQuizToolVisibility($course, 0, false));
        self::assertNull(Tracking::getQuizToolVisibility($course + 1000000, 0, false));
    }

    public function testOnlyTheCourseWideLinkOfTheToolGivesItsVisibility(): void
    {
        [$course, $node, , $session] = $this->fixture('w4c-vis-b');
        $this->tool($course, $node);

        $this->link($node, $course, ResourceLink::VISIBILITY_DRAFT);
        self::assertSame(ResourceLink::VISIBILITY_DRAFT, Tracking::getQuizToolVisibility($course, 0, false));
        self::assertSame(ResourceLink::VISIBILITY_DRAFT, Tracking::getQuizToolVisibility($course, 0, true));

        // A link of a session, of one user, of one class, of one group or a deleted one is not the tool's own.
        $this->conn()->executeStatement('DELETE FROM resource_link WHERE resource_node_id = ?', [$node]);
        $this->link($node, $course, ResourceLink::VISIBILITY_DRAFT, ['session_id' => $session]);
        $this->link($node, $course, ResourceLink::VISIBILITY_DRAFT, ['user_id' => 1]);
        $groupId = (int) $this->createGroup('w4c-vis-group', $this->getCourse($course))->getIid();
        $this->link($node, $course, ResourceLink::VISIBILITY_DRAFT, ['group_id' => $groupId]);
        $userGroupId = (int) $this->createUserGroup('w4c-vis-ug')->getId();
        $this->link($node, $course, ResourceLink::VISIBILITY_DRAFT, ['usergroup_id' => $userGroupId]);
        $this->link($node, $course, ResourceLink::VISIBILITY_DRAFT, ['deleted_at' => '2020-02-02 00:00:00']);
        self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, Tracking::getQuizToolVisibility($course, 0, false));

        // A link of another course on the same node is not the tool's either.
        $otherCourse = (int) $this->createCourse('w4c-vis-b-x')->getId();
        $this->link($node, $otherCourse, ResourceLink::VISIBILITY_DRAFT);
        self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, Tracking::getQuizToolVisibility($course, 0, false));
    }

    public function testASessionToolComesFirstInItsSessionAndNeverInTheGlobalView(): void
    {
        [$course, $node, $sessionNode, $session] = $this->fixture('w4c-vis-c');
        $this->tool($course, $node);
        $this->link($node, $course, ResourceLink::VISIBILITY_PUBLISHED);
        $this->tool($course, $sessionNode, $session);
        $this->link($sessionNode, $course, ResourceLink::VISIBILITY_DRAFT, ['session_id' => $session]);

        // The tool of the base course was created first: outside the session it wins.
        self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, Tracking::getQuizToolVisibility($course, 0, false));
        self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, Tracking::getQuizToolVisibility($course, $session + 1000000, false));
        self::assertSame(ResourceLink::VISIBILITY_DRAFT, Tracking::getQuizToolVisibility($course, $session, false));
        // The global report only reads the tool of the base course.
        self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, Tracking::getQuizToolVisibility($course, $session, true));
    }

    public function testAGlobalReportIgnoresACourseWhoseQuizToolExistsOnlyInASession(): void
    {
        [$course, , $sessionNode, $session] = $this->fixture('w4c-vis-d');
        $this->tool($course, $sessionNode, $session);
        $this->link($sessionNode, $course, ResourceLink::VISIBILITY_DRAFT, ['session_id' => $session]);

        self::assertNull(Tracking::getQuizToolVisibility($course, $session, true));
        self::assertSame(ResourceLink::VISIBILITY_DRAFT, Tracking::getQuizToolVisibility($course, $session, false));
    }

    private function quiz(string $title): int
    {
        $this->conn()->insert('c_quiz', ['title' => $title, 'type' => 0, 'random' => 0, 'random_answers' => 0, 'results_disabled' => 0, 'max_attempt' => 0, 'feedback_type' => 0, 'expired_time' => 0, 'propagate_neg' => 0, 'review_answers' => 0, 'random_by_category' => 0, 'display_category_name' => 0, 'prevent_backwards' => 0, 'hide_question_number' => 0, 'hide_question_title' => 0, 'show_question_max_score' => 0, 'show_previous_button' => 0, 'hide_attempts_table' => 0, 'allow_question_feedback_reports' => 0, 'display_chart_degree_certainty' => 0, 'send_email_chart_degree_certainty' => 0, 'not_display_balance_percentage_categorie_question' => 0, 'display_chart_degree_certainty_category' => 0, 'gather_questions_categories' => 0, 'hide_question_type' => 0, 'page_result_configuration' => '[]']);

        return (int) $this->conn()->lastInsertId();
    }

    private function attempt(int $user, int $course, ?int $session, int $quiz, float $score, float $max = 10.0): int
    {
        $this->conn()->insert('track_e_exercises', [
            'exe_user_id' => $user, 'c_id' => $course, 'session_id' => $session, 'exe_exo_id' => $quiz,
            'exe_date' => '2020-01-01 10:00:00', 'score' => $score, 'max_score' => $max, 'user_ip' => '10.0.0.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn()->lastInsertId();
    }

    public function testAttemptsAreCountedPerUserExerciseCourseAndSession(): void
    {
        $c1 = (int) $this->createCourse('w4c-at-c1')->getId();
        $c2 = (int) $this->createCourse('w4c-at-c2')->getId();
        $s1 = (int) $this->createSession('w4c-at-s1')->getId();
        $u = (int) $this->createUser('w4c-at-u')->getId();
        $v = (int) $this->createUser('w4c-at-v')->getId();
        $q1 = $this->quiz('w4c quiz 1');
        $q2 = $this->quiz('w4c quiz 2');

        $this->attempt($u, $c1, null, $q1, 1);
        $this->attempt($u, $c1, null, $q1, 2);
        $this->attempt($u, $c1, $s1, $q1, 4);
        $this->attempt($u, $c2, null, $q1, 5);
        $this->attempt($u, $c1, null, $q2, 6);
        $this->attempt($v, $c1, null, $q1, 7);

        // Session 0 is the attempts made outside any session (stored without session); a session id, that session only.
        self::assertSame(2, Tracking::countExerciseAttempts($c1, $q1, $u, 0));
        self::assertSame(1, Tracking::countExerciseAttempts($c1, $q1, $u, $s1));
        self::assertSame(1, Tracking::countExerciseAttempts($c2, $q1, $u, 0));
        self::assertSame(1, Tracking::countExerciseAttempts($c1, $q2, $u, 0));
        self::assertSame(1, Tracking::countExerciseAttempts($c1, $q1, $v, 0));
        self::assertSame(0, Tracking::countExerciseAttempts($c1, $q1, $v, $s1));
        self::assertSame(0, Tracking::countExerciseAttempts($c1, $q1, $u + 1000000, 0));
    }

    public function testTheBestAttemptIsTheHighestScoreOfThatSessionAndOfNoSessionForZero(): void
    {
        $c1 = (int) $this->createCourse('w4c-be-c1')->getId();
        $c2 = (int) $this->createCourse('w4c-be-c2')->getId();
        $s1 = (int) $this->createSession('w4c-be-s1')->getId();
        $u = (int) $this->createUser('w4c-be-u')->getId();
        $v = (int) $this->createUser('w4c-be-v')->getId();
        $q1 = $this->quiz('w4c best 1');
        $q2 = $this->quiz('w4c best 2');

        $this->attempt($u, $c1, null, $q1, 3, 10);
        $this->attempt($u, $c1, null, $q1, 8.5, 20);
        $this->attempt($u, $c1, null, $q1, 6, 10);
        $this->attempt($u, $c1, $s1, $q1, 9.5, 10);    // another context: not the one of session 0
        $this->attempt($u, $c1, $s1, $q1, 2, 5);
        $this->attempt($u, $c2, null, $q1, 10, 10);
        $this->attempt($u, $c1, null, $q2, 10, 10);
        $this->attempt($v, $c1, null, $q1, 10, 10);

        self::assertSame(['score' => 8.5, 'max_score' => 20.0], Tracking::getBestExerciseAttempt($c1, $q1, $u, 0));
        self::assertSame(['score' => 9.5, 'max_score' => 10.0], Tracking::getBestExerciseAttempt($c1, $q1, $u, $s1));
        self::assertSame(['score' => 10.0, 'max_score' => 10.0], Tracking::getBestExerciseAttempt($c2, $q1, $u, 0));
        self::assertNull(Tracking::getBestExerciseAttempt($c1, $q1, $v, $s1));
        self::assertNull(Tracking::getBestExerciseAttempt($c1, $q2, $u, $s1));
        self::assertNull(Tracking::getBestExerciseAttempt($c1, $q1, $u + 1000000, 0));
    }

    public function testTheBestAttemptOfTheFirstEqualScoreWins(): void
    {
        $c1 = (int) $this->createCourse('w4c-ti-c1')->getId();
        $u = (int) $this->createUser('w4c-ti-u')->getId();
        $q1 = $this->quiz('w4c tie 1');
        $this->attempt($u, $c1, null, $q1, 5, 10);
        $this->attempt($u, $c1, null, $q1, 5, 20);

        self::assertSame(['score' => 5.0, 'max_score' => 10.0], Tracking::getBestExerciseAttempt($c1, $q1, $u, 0));
    }
}
