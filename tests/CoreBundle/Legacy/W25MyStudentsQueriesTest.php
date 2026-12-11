<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use Doctrine\DBAL\Connection;
use ExerciseLib;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

/**
 * The four queries of my_space/myStudents.php, extracted into Tracking::countCourseAccesses,
 * CourseManager::getCourseIdsOfUserExceptHrm, SessionManager::getCourseSubscriptionsOfUser and
 * ExerciseLib::getLastOpenAttemptId.
 */
final class W25MyStudentsQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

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
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function access(int $user, int $course, int $session): void
    {
        $this->conn()->insert('track_e_course_access', [
            'user_id' => $user, 'c_id' => $course, 'session_id' => $session, 'counter' => 1,
            'login_course_date' => '2020-01-01 10:00:00', 'user_ip' => '10.0.0.1',
        ]);
    }

    private function subscribeCourse(int $user, int $course, int $relationType): void
    {
        $this->conn()->insert('course_rel_user', [
            'user_id' => $user, 'c_id' => $course, 'relation_type' => $relationType, 'status' => 5, 'progress' => 0,
        ]);
    }

    private function subscribeSession(int $user, int $session, int $course, int $status = 0): void
    {
        $this->conn()->insert('session_rel_course_rel_user', [
            'user_id' => $user, 'session_id' => $session, 'c_id' => $course, 'status' => $status,
            'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0,
        ]);
    }

    private function quiz(string $title): int
    {
        $this->conn()->insert('c_quiz', ['title' => $title, 'type' => 0, 'random' => 0, 'random_answers' => 0, 'results_disabled' => 0, 'max_attempt' => 0, 'feedback_type' => 0, 'expired_time' => 0, 'propagate_neg' => 0, 'review_answers' => 0, 'random_by_category' => 0, 'display_category_name' => 0, 'prevent_backwards' => 0, 'hide_question_number' => 0, 'hide_question_title' => 0, 'show_question_max_score' => 0, 'show_previous_button' => 0, 'hide_attempts_table' => 0, 'allow_question_feedback_reports' => 0, 'display_chart_degree_certainty' => 0, 'send_email_chart_degree_certainty' => 0, 'not_display_balance_percentage_categorie_question' => 0, 'display_chart_degree_certainty_category' => 0, 'gather_questions_categories' => 0, 'hide_question_type' => 0, 'page_result_configuration' => '[]']);

        return (int) $this->conn()->lastInsertId();
    }

    private function attempt(int $user, int $course, ?int $session, int $quiz, string $status, string $date): int
    {
        $this->conn()->insert('track_e_exercises', [
            'exe_user_id' => $user, 'c_id' => $course, 'session_id' => $session, 'exe_exo_id' => $quiz,
            'exe_date' => $date, 'score' => 0, 'max_score' => 10, 'user_ip' => '10.0.0.1',
            'status' => $status, 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $this->conn()->lastInsertId();
    }

    public function testCourseAccessesAreCountedPerUserCourseAndSession(): void
    {
        $c1 = (int) $this->createCourse('w25ms-c1')->getId();
        $c2 = (int) $this->createCourse('w25ms-c2')->getId();
        $s1 = (int) $this->createSession('w25ms-s1')->getId();
        $u = (int) $this->createUser('w25ms-u')->getId();
        $v = (int) $this->createUser('w25ms-v')->getId();
        $deleted = (int) $this->createUser('w25ms-d')->getId();
        $this->conn()->update('user', ['active' => -2], ['id' => $deleted]);

        $this->access($u, $c1, 0);
        $this->access($u, $c1, 0);
        $this->access($u, $c1, 0);
        $this->access($u, $c1, $s1);
        $this->access($u, $c2, 0);
        $this->access($v, $c1, 0);
        $this->access($deleted, $c1, 0);

        self::assertSame(3, Tracking::countCourseAccesses($u, $c1, 0));
        self::assertSame(1, Tracking::countCourseAccesses($u, $c1, $s1));
        self::assertSame(1, Tracking::countCourseAccesses($u, $c2, 0));
        self::assertSame(0, Tracking::countCourseAccesses($u, $c2, $s1));
        self::assertSame(1, Tracking::countCourseAccesses($v, $c1, 0));
        // A soft-deleted user is not filtered out.
        self::assertSame(1, Tracking::countCourseAccesses($deleted, $c1, 0));
        self::assertSame(0, Tracking::countCourseAccesses($u + 1000000, $c1, 0));
    }

    public function testCourseIdsOfAUserLeaveOutTheHrmRelationOnly(): void
    {
        $c1 = (int) $this->createCourse('w25ms-d1')->getId();
        $c2 = (int) $this->createCourse('w25ms-d2')->getId();
        $c3 = (int) $this->createCourse('w25ms-d3')->getId();
        $c4 = (int) $this->createCourse('w25ms-d4')->getId();
        $u = (int) $this->createUser('w25ms-du')->getId();
        $v = (int) $this->createUser('w25ms-dv')->getId();

        // COURSE_RELATION_TYPE_COURSE_MANAGER and COURSE_RELATION_TYPE_RRHH are both 1: only 0 and 2 are kept.
        $this->subscribeCourse($u, $c1, 2);
        $this->subscribeCourse($u, $c2, 0);
        $this->subscribeCourse($u, $c3, COURSE_RELATION_TYPE_RRHH);
        $this->subscribeCourse($v, $c4, 0);

        $ids = CourseManager::getCourseIdsOfUserExceptHrm($u);
        sort($ids);
        $expected = [$c1, $c2];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertSame([$c4], CourseManager::getCourseIdsOfUserExceptHrm($v));
        self::assertSame([], CourseManager::getCourseIdsOfUserExceptHrm($u + 1000000));
    }

    public function testCourseSubscriptionsOfAUserInSessionsKeepEveryRowAndStatus(): void
    {
        $c1 = (int) $this->createCourse('w25ms-e1')->getId();
        $c2 = (int) $this->createCourse('w25ms-e2')->getId();
        $s1 = (int) $this->createSession('w25ms-es1')->getId();
        $s2 = (int) $this->createSession('w25ms-es2')->getId();
        $u = (int) $this->createUser('w25ms-eu')->getId();
        $v = (int) $this->createUser('w25ms-ev')->getId();

        $this->subscribeSession($u, $s1, $c1);
        $this->subscribeSession($u, $s1, $c2, 2);
        $this->subscribeSession($u, $s2, $c1);
        $this->subscribeSession($v, $s1, $c1);

        $rows = SessionManager::getCourseSubscriptionsOfUser($u);
        usort($rows, static fn (array $a, array $b): int => [$a['session_id'], $a['c_id']] <=> [$b['session_id'], $b['c_id']]);
        $expected = [
            ['session_id' => $s1, 'c_id' => $c1],
            ['session_id' => $s1, 'c_id' => $c2],
            ['session_id' => $s2, 'c_id' => $c1],
        ];
        usort($expected, static fn (array $a, array $b): int => [$a['session_id'], $a['c_id']] <=> [$b['session_id'], $b['c_id']]);
        self::assertSame($expected, $rows);
        self::assertSame([], SessionManager::getCourseSubscriptionsOfUser($u + 1000000));
    }

    public function testLastOpenAttemptIsTheLatestEmptyStatusOneOfTheUserTestCourseAndSession(): void
    {
        $c1 = (int) $this->createCourse('w25ms-f1')->getId();
        $c2 = (int) $this->createCourse('w25ms-f2')->getId();
        $s1 = (int) $this->createSession('w25ms-fs1')->getId();
        $s2 = (int) $this->createSession('w25ms-fs2')->getId();
        $u = (int) $this->createUser('w25ms-fu')->getId();
        $v = (int) $this->createUser('w25ms-fv')->getId();
        $q1 = $this->quiz('w25ms quiz 1');
        $q2 = $this->quiz('w25ms quiz 2');

        $old = $this->attempt($u, $c1, null, $q1, '', '2020-01-01 10:00:00');
        $this->attempt($u, $c1, null, $q1, 'incomplete', '2020-01-05 10:00:00');
        $this->attempt($u, $c1, null, $q1, 'completed', '2020-01-06 10:00:00');
        $latest = $this->attempt($u, $c1, null, $q1, '', '2020-01-03 10:00:00');
        $this->attempt($u, $c1, $s1, $q1, '', '2020-01-09 10:00:00');
        $this->attempt($u, $c2, null, $q1, '', '2020-01-10 10:00:00');
        $this->attempt($u, $c1, null, $q2, '', '2020-01-11 10:00:00');
        $this->attempt($v, $c1, null, $q1, '', '2020-01-12 10:00:00');
        $inSession = $this->attempt($u, $c1, $s2, $q1, '', '2020-01-02 10:00:00');
        $inSessionLater = $this->attempt($u, $c1, $s2, $q1, '', '2020-01-04 10:00:00');
        self::assertNotSame($old, $latest);

        // Session 0 means attempts made outside any session; a session id restricts to that session only.
        self::assertSame($latest, ExerciseLib::getLastOpenAttemptId($q1, $u, $c1, 0));
        self::assertSame($inSessionLater, ExerciseLib::getLastOpenAttemptId($q1, $u, $c1, $s2));
        self::assertNotSame($inSession, ExerciseLib::getLastOpenAttemptId($q1, $u, $c1, $s2));
        self::assertNull(ExerciseLib::getLastOpenAttemptId($q2, $v, $c1, 0));
        self::assertNull(ExerciseLib::getLastOpenAttemptId($q2, $u, $c2, 0));
        self::assertNull(ExerciseLib::getLastOpenAttemptId($q1, $v, $c1, $s1));
        self::assertNull(ExerciseLib::getLastOpenAttemptId($q1, $u + 1000000, $c1, 0));
    }

    public function testNoOpenAttemptWhenEveryAttemptIsCompleted(): void
    {
        $c1 = (int) $this->createCourse('w25ms-g1')->getId();
        $u = (int) $this->createUser('w25ms-gu')->getId();
        $q1 = $this->quiz('w25ms quiz 3');
        $this->attempt($u, $c1, null, $q1, 'completed', '2020-01-01 10:00:00');
        self::assertNull(ExerciseLib::getLastOpenAttemptId($q1, $u, $c1, 0));
    }
}
