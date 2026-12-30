<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContextResolver;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingSectionQueryService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use ExerciseLib;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization of the exam results grids (ExerciseLib::get_exam_results_data() and get_count_exam_results(),
 * fed by model.ajax.php get_exercise_results, get_exercise_results_report): every
 * search operator of the grid, the group operator and the single search rule, the group filters, the sort, the
 * paging, the session, course, user status and quiz link scoping, and who may read them. Fixtures start with "eg_".
 *
 * The conditions are built by conditions(): that single method is the contract between model.ajax.php and the
 * library, so the assertions do not change when the shape of the conditions does.
 */
final class ExerciseLibExamResultsGridTest extends KernelTestCase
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
        $_SERVER['HTTP_USER_AGENT'] = 'eg_agent';
        $_SERVER['REQUEST_URI'] = '/eg_uri';
        unset($_GET['gradebook'], $_GET['filter_by_user']);
        $this->setSetting('tracking.hide_ip_address', 'false');
        $this->setSetting('exercise.exercise_hide_ip', 'false');
        $this->setSetting('exercise.show_exercise_session_attempts_in_base_course', 'false');
    }

    // ---------------------------------------------------------------- the contract with model.ajax.php

    /**
     * What model.ajax.php hands to the library for a grid request.
     *
     * @param list<array{0: string, 1: string, 2: string}> $rules        [field, operator, value]
     * @param array{0: string, 1: string, 2: string}|null  $search       the single search rule
     * @param int                                          $userId       the filter_by_user parameter
     * @param int[]                                        $userIdIn     an HRM's own followed learners: scopes the whole grid
     * @param int                                          $toolbarGroup the group_id_in_toolbar parameter
     * @param bool                                         $finishedOnly the report: only the attempts with an empty status
     * @param string                                       $after        the report: only the attempts after this date
     */
    private function conditions(
        array $rules = [],
        string $groupOperator = 'AND',
        ?array $search = null,
        int $userId = 0,
        array $userIdIn = [],
        int $toolbarGroup = 0,
        bool $finishedOnly = false,
        string $after = ''
    ): array {
        $conditions = [
            'filters' => array_map(static fn (array $rule): GridFilter => new GridFilter($rule[0], $rule[1], $rule[2]), $rules),
            'group_operator' => $groupOperator,
            'search_filter' => null !== $search ? new GridFilter($search[0], $search[1], $search[2]) : null,
        ];
        if ($userId > 0) {
            $conditions['user_id'] = $userId;
        }
        if ([] !== $userIdIn) {
            $conditions['user_id_in'] = $userIdIn;
        }
        if ($toolbarGroup > 0) {
            $conditions['group_id'] = $toolbarGroup;
        }
        if ($finishedOnly) {
            $conditions['finished_only'] = true;
            if ('' !== $after) {
                $conditions['exe_date_after'] = $after;
            }
        }

        return $conditions;
    }

    // ---------------------------------------------------------------- fixtures

    private function setContext(User $user, Course $course, int $sessionId = 0): void
    {
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        ChamiloSession::write('_real_cid', $course->getId());
        ChamiloSession::write('_cid', $course->getCode());
        ChamiloSession::write('_course', api_get_course_info($course->getCode()));
        ChamiloSession::write('sid', $sessionId);
        ChamiloSession::erase('login_as');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    private function ctx(int $sessionId = 0): void
    {
        $this->setContext($this->getUser('admin'), $this->getCourse(1), $sessionId);
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function rawUser(string $suffix, string $first = '', string $last = '', int $status = 5, string $code = '', int $active = 1): int
    {
        $name = 'eg_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', ?, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), ?)',
            [$name, $name, $name.'@example.com', $name.'@example.com', '' === $first ? 'First'.$suffix : $first, '' === $last ? 'Last'.$suffix : $last, $status, $active, $code]
        );
        $id = (int) $this->conn->lastInsertId();
        $this->conn->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);

        return $id;
    }

    private function rawSession(string $title): int
    {
        $this->conn->insert('session', [
            'title' => 'eg_'.$title,
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    /**
     * A quiz linked to the course through live (or soft-deleted) resource links on a spare node.
     *
     * @param int[] $courseIds the courses to link (a link per course, none for no link)
     */
    private function quiz(array $o = [], array $courseIds = [1], ?string $deletedAt = null): int
    {
        $this->spare ??= $this->conn->fetchFirstColumn(
            'SELECT id FROM resource_node WHERE id NOT IN (SELECT resource_node_id FROM c_quiz WHERE resource_node_id IS NOT NULL)'
            .' AND id NOT IN (SELECT resource_node_id FROM resource_link WHERE resource_node_id IS NOT NULL) ORDER BY id DESC LIMIT 12'
        );
        $this->assertGreaterThan($this->nextNode, \count($this->spare), 'fixture needs spare resource nodes');
        $node = (int) $this->spare[$this->nextNode++];
        $this->conn->insert('c_quiz', $o + [
            'title' => 'eg_quiz_'.(++$this->seq),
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
        $quizId = (int) $this->conn->lastInsertId();
        foreach ($courseIds as $courseId) {
            $now = '2020-01-01 00:00:00';
            $this->conn->insert('resource_link', [
                'resource_node_id' => $node,
                'c_id' => $courseId,
                'visibility' => 2,
                'display_order' => 0,
                'resource_type_group' => 1,
                'deleted_at' => $deletedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $quizId;
    }

    private function exe(array $o): int
    {
        $this->conn->insert('track_e_exercises', $o + [
            'exe_user_id' => 1,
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

    private function qualify(int $exeId, int $author, int $final): void
    {
        $this->conn->insert('track_e_attempt_qualify', [
            'exe_id' => $exeId,
            'question_id' => 0,
            'marks' => 1,
            'insert_date' => '2020-01-01 10:00:00',
            'author' => $author,
            'teacher_comment' => '',
            'session_id' => 0,
            'final' => $final,
        ]);
    }

    private function group(string $title): int
    {
        $this->conn->insert('c_group_info', [
            'title' => $title,
            'status' => 1,
            'description' => '',
            'max_student' => 0,
            'doc_state' => 0,
            'calendar_state' => 0,
            'work_state' => 0,
            'announcements_state' => 0,
            'forum_state' => 0,
            'wiki_state' => 0,
            'chat_state' => 0,
            'self_registration_allowed' => 0,
            'self_unregistration_allowed' => 0,
            'document_access' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function join(int $userId, int $groupId, int $courseId = 1): void
    {
        $this->conn->insert('c_group_rel_user', ['user_id' => $userId, 'group_id' => $groupId, 'c_id' => $courseId, 'status' => 0, 'role' => '']);
    }

    /**
     * @return int[] the exe ids of the list, in order
     */
    private function ids(int $quiz, array|string $conditions = '', ?string $column = 'exe_id', string $direction = 'asc', int $from = 0, int $count = 100, bool $showSession = false, int $courseId = 1, bool $onlyIds = false): array
    {
        $rows = ExerciseLib::get_exam_results_data($from, $count, $column, $direction, $quiz, $conditions, false, $courseId, $showSession, true, [], false, false, $onlyIds);
        self::assertIsArray($rows);

        return array_map(static fn (array $row): int => (int) $row['exe_id'], $rows);
    }

    private function total(int $quiz, array|string $conditions = '', bool $showSession = false, int $courseId = 1): int
    {
        return (int) ExerciseLib::get_count_exam_results($quiz, $conditions, $courseId, $showSession);
    }

    /**
     * Three learners, one attempt each, with distinct values in every column of the grid.
     *
     * @return array{quiz: int, exe: int[], user: int[]}
     */
    private function trio(): array
    {
        $this->ctx();
        $quiz = $this->quiz();
        $users = [
            $this->rawUser('eg_a', 'Cora', 'Alba', 5, 'C3'),
            $this->rawUser('eg_b', 'Abel', 'Zorn', 5, 'A1'),
            $this->rawUser('eg_c', 'Bert', 'Mink', 5, 'B2'),
        ];
        $exe = [
            $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $users[0], 'score' => 3, 'max_score' => 10, 'exe_duration' => 120, 'start_date' => '2020-01-03 09:00:00', 'exe_date' => '2020-01-02 10:00:00', 'user_ip' => '10.0.0.9', 'orig_lp_id' => 0]),
            $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $users[1], 'score' => 9, 'max_score' => 10, 'exe_duration' => 600, 'start_date' => '2020-01-01 09:00:00', 'exe_date' => '2020-01-03 10:00:00', 'user_ip' => '10.0.0.3', 'orig_lp_id' => 0]),
            $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $users[2], 'score' => 5, 'max_score' => 10, 'exe_duration' => 60, 'start_date' => '2020-01-02 09:00:00', 'exe_date' => '2020-01-01 10:00:00', 'user_ip' => '10.0.0.5', 'orig_lp_id' => 0]),
        ];

        return ['quiz' => $quiz, 'exe' => $exe, 'user' => $users];
    }

    // ---------------------------------------------------------------- operators

    /**
     * @param int[] $expected indexes of the attempts of trio(), in exe_id order
     */
    #[DataProvider('operatorProvider')]
    public function testEverySearchOperator(string $field, string $operator, string $value, array $expected): void
    {
        $t = $this->trio();

        $conditions = $this->conditions([[$field, $operator, $value]]);

        $want = array_map(static fn (int $i): int => $t['exe'][$i], $expected);
        self::assertSame($want, $this->ids($t['quiz'], $conditions));
        self::assertSame(\count($want), $this->total($t['quiz'], $conditions));
    }

    public static function operatorProvider(): iterable
    {
        yield 'firstname eq' => ['firstname', 'eq', 'Abel', [1]];

        yield 'firstname ne' => ['firstname', 'ne', 'Abel', [0, 2]];

        yield 'firstname lt' => ['firstname', 'lt', 'Bert', [1]];

        yield 'firstname le' => ['firstname', 'le', 'Bert', [1, 2]];

        yield 'firstname gt' => ['firstname', 'gt', 'Bert', [0]];

        yield 'firstname ge' => ['firstname', 'ge', 'Bert', [0, 2]];

        yield 'firstname bw' => ['firstname', 'bw', 'Ab', [1]];

        yield 'firstname bn' => ['firstname', 'bn', 'Ab', [0, 2]];

        yield 'firstname ew' => ['firstname', 'ew', 'ert', [2]];

        yield 'firstname en' => ['firstname', 'en', 'ert', [0, 1]];

        yield 'firstname cn' => ['firstname', 'cn', 'or', [0]];

        yield 'firstname nc' => ['firstname', 'nc', 'or', [1, 2]];

        yield 'firstname in' => ['firstname', 'in', 'be', [1, 2]];

        yield 'firstname ni' => ['firstname', 'ni', 'be', [0]];

        yield 'lastname' => ['lastname', 'eq', 'Mink', [2]];

        yield 'username' => ['username', 'cn', 'eg_eg_b', [1]];

        yield 'official_code' => ['official_code', 'eq', 'B2', [2]];

        yield 'score ge' => ['score', 'ge', '5', [1, 2]];

        yield 'score lt' => ['score', 'lt', '5', [0]];

        yield 'exe_duration' => ['exe_duration', 'eq', '600', [1]];

        yield 'start_date' => ['start_date', 'ge', '2020-01-02', [0, 2]];

        yield 'exe_date' => ['exe_date', 'lt', '2020-01-02', [2]];

        yield 'user_ip' => ['user_ip', 'ew', '.9', [0]];

        yield 'wildcard stays' => ['firstname', 'bw', 'Co_a', [0]];

        yield 'quote is a value' => ['firstname', 'eq', "x' OR '1'='1", []];
    }

    public function testTheGroupOperatorAndTheSearchRuleCombineLikeTheGrid(): void
    {
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];
        $rules = [['firstname', 'eq', 'Cora'], ['score', 'ge', '9']];

        self::assertSame([$a, $b], $this->ids($t['quiz'], $this->conditions($rules, 'OR')));
        self::assertSame([], $this->ids($t['quiz'], $this->conditions($rules, 'AND')));
        self::assertSame([$b], $this->ids($t['quiz'], $this->conditions([['score', 'ge', '5']], 'AND', ['firstname', 'eq', 'Abel'])), 'The single search rule is AND-ed');
        self::assertSame([$a, $b, $c], $this->ids($t['quiz'], $this->conditions([], 'AND', ['firstname', 'ne', 'nobody'])));
        self::assertSame([$b], $this->ids($t['quiz'], $this->conditions([['score', 'ge', '9'], ['firstname', 'eq', 'Cora']], 'OR', ['lastname', 'eq', 'Zorn'])));
        self::assertSame([], $this->ids($t['quiz'], $this->conditions($rules, 'AND', ['firstname', 'eq', 'Cora'])));
        self::assertSame(2, $this->total($t['quiz'], $this->conditions($rules, 'OR', ['score', 'ge', '3'])));
    }

    public function testTheToolbarFiltersOfTheGrid(): void
    {
        $t = $this->trio();

        self::assertSame([$t['exe'][2]], $this->ids($t['quiz'], $this->conditions(userId: $t['user'][2])));
        self::assertSame([$t['exe'][2]], $this->ids($t['quiz'], $this->conditions([['score', 'ge', '3']], userId: $t['user'][2])));
        self::assertSame([], $this->ids($t['quiz'], $this->conditions([['score', 'ge', '6']], userId: $t['user'][2])));
        self::assertSame(1, $this->total($t['quiz'], $this->conditions(userId: $t['user'][2])));
    }

    public function testUserIdInScopesTheGridToAFixedSetOfLearners(): void
    {
        // legacy-tools-02: an HRM with no teaching relationship to the course must only ever read
        // their own followed learners' attempts; model.ajax.php enforces this by setting user_id_in,
        // never by trusting an arbitrary filter_by_user. This proves the library side of that scoping.
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];
        [$ua, $ub] = $t['user'];

        self::assertSame([$a, $b], $this->ids($t['quiz'], $this->conditions(userIdIn: [$ua, $ub])), 'only the two followed learners, never the third');
        self::assertSame(2, $this->total($t['quiz'], $this->conditions(userIdIn: [$ua, $ub])));
        self::assertSame([], $this->ids($t['quiz'], $this->conditions(userIdIn: [999999])), 'a learner the HRM does not follow is never leaked through');
        self::assertSame([$b], $this->ids($t['quiz'], $this->conditions([['score', 'ge', '5']], userIdIn: [$ua, $ub])), 'combines with a grid filter like any other condition');
    }

    // ---------------------------------------------------------------- sort and paging

    /**
     * @param int[] $ascending indexes of the attempts of trio(), sorted ascending by the column
     */
    #[DataProvider('sortProvider')]
    public function testSortColumns(string $column, array $ascending): void
    {
        $t = $this->trio();
        $asc = array_map(static fn (int $i): int => $t['exe'][$i], $ascending);

        self::assertSame($asc, $this->ids($t['quiz'], '', $column, 'asc'));
        self::assertSame(array_reverse($asc), $this->ids($t['quiz'], '', $column, 'DESC'));
        self::assertSame($asc, $this->ids($t['quiz'], '', $column, 'sideways'), 'An unknown direction is ascending');
    }

    public static function sortProvider(): iterable
    {
        yield 'exe_id' => ['exe_id', [0, 1, 2]];

        yield 'firstname' => ['firstname', [1, 2, 0]];

        yield 'lastname' => ['lastname', [0, 2, 1]];

        yield 'username' => ['username', [0, 1, 2]];

        yield 'official_code' => ['official_code', [1, 2, 0]];

        yield 'score' => ['score', [0, 2, 1]];

        yield 'exe_duration' => ['exe_duration', [2, 0, 1]];

        yield 'start_date' => ['start_date', [1, 2, 0]];

        yield 'exe_date' => ['exe_date', [2, 0, 1]];

        yield 'user_ip' => ['user_ip', [1, 2, 0]];
    }

    public function testSortByGroupAndByCompletionStatus(): void
    {
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];
        // Group ids: zeta < alpha < mid, titles: alpha < mid < zeta; user ids: a < b < c
        $zeta = $this->group('eg_sort_zeta');
        $alpha = $this->group('eg_sort_alpha');
        $mid = $this->group('eg_sort_mid');
        $this->join($t['user'][0], $zeta);
        $this->join($t['user'][2], $alpha);
        $this->join($t['user'][1], $mid);
        $this->conn->executeStatement("UPDATE track_e_exercises SET status = 'incomplete' WHERE exe_id = ?", [$a]);
        $filter = $this->conditions([['group_id', 'ne', '0']]);

        self::assertSame([$c, $b, $a], $this->ids($t['quiz'], $filter, 'group_name', 'asc'), 'sorted by the group title');
        self::assertSame([$a, $b, $c], $this->ids($t['quiz'], $filter, 'group_name', 'desc'));
        self::assertSame([$a, $c, $b], $this->ids($t['quiz'], $filter, 'group_id', 'asc'), 'sorted by the group id');
        self::assertSame([$b, $c, $a], $this->ids($t['quiz'], $filter, 'group_id', 'desc'));
        self::assertSame($a, $this->ids($t['quiz'], '', 'status', 'desc')[0], 'sorted by the status of the attempt');
        self::assertSame($a, $this->ids($t['quiz'], '', 'status', 'asc')[2]);
        self::assertSame($a, $this->ids($t['quiz'], '', 'completion_status', 'desc')[0]);
        self::assertEqualsCanonicalizing([$b, $c], \array_slice($this->ids($t['quiz'], '', 'status', 'desc'), 1));
    }

    public function testNoSortColumnKeepsEveryRow(): void
    {
        $t = $this->trio();

        $ids = $this->ids($t['quiz'], '', null);

        self::assertEqualsCanonicalizing($t['exe'], $ids);
    }

    public function testPagingAndTheOnlyIdsMode(): void
    {
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];

        self::assertSame([$a, $b], $this->ids($t['quiz'], '', 'exe_id', 'asc', 0, 2));
        self::assertSame([$c], $this->ids($t['quiz'], '', 'exe_id', 'asc', 2, 2));
        self::assertSame([], $this->ids($t['quiz'], '', 'exe_id', 'asc', 3, 2));
        self::assertSame([], $this->ids($t['quiz'], '', 'exe_id', 'asc', 0, 0));
        self::assertSame([$a, $b, $c], $this->ids($t['quiz'], '', 'exe_id', 'asc', 0, 1, false, 1, true), 'The only-ids mode has no limit');
        self::assertSame(3, $this->total($t['quiz']));
    }

    public function testAnSqlFragmentOrAColumnOutsideTheGridIsRefused(): void
    {
        $t = $this->trio();

        foreach ([' AND te.score >= 4 ', 'AND 1 = 1'] as $fragment) {
            try {
                $this->ids($t['quiz'], $fragment);
                self::fail('An SQL fragment must be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['password', 'te.score', '1 OR 1=1'] as $field) {
            try {
                $this->ids($t['quiz'], $this->conditions([[$field, 'eq', 'x']]));
                self::fail('A rule on the column "'.$field.'" must be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->ids($t['quiz'], $this->conditions([['firstname', 'eq', "x'; DROP TABLE user; --"]])));
        self::assertSame(3, $this->total($t['quiz']));
    }

    public function testAnUnknownSortColumnFallsBackToTheFirstNameAndPagingIsClamped(): void
    {
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];

        self::assertSame([$b, $c, $a], $this->ids($t['quiz'], '', 'lp'), 'Abel, Bert, Cora');
        self::assertSame([$b, $c, $a], $this->ids($t['quiz'], '', '`firstname`; DROP TABLE user'));
        self::assertSame([$a], $this->ids($t['quiz'], '', 'exe_id', 'asc', -5, 1), 'a negative offset is 0');
        self::assertSame([], $this->ids($t['quiz'], '', 'exe_id', 'asc', 0, -1), 'a negative count is 0');
    }

    // ---------------------------------------------------------------- the status of an attempt

    public function testRevisedAttemptsAndTheValidatedFilter(): void
    {
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];
        $this->qualify($a, 1, 1);
        $this->qualify($a, 1, 1);
        $this->qualify($b, 1, 0);
        $this->qualify($c, 0, 1);

        self::assertSame([$a], $this->ids($t['quiz'], $this->conditions([['revised', 'eq', '1']])));
        self::assertSame([$b, $c], $this->ids($t['quiz'], $this->conditions([['revised', 'eq', '0']])));
        self::assertSame($a, $this->ids($t['quiz'], '', 'revised', 'desc')[0], 'the validated attempt first');
        self::assertSame($a, $this->ids($t['quiz'], '', 'revised', 'asc')[2], 'and last');
        self::assertSame(1, $this->total($t['quiz'], $this->conditions([['revised', 'eq', '1']])), 'duplicate qualifications do not duplicate the attempt');

        $rows = ExerciseLib::get_exam_results_data(0, 10, 'exe_id', 'asc', $t['quiz'], '', false, 1, false, true);
        self::assertStringContainsString(get_lang('Validated'), $rows[0]['status']);
        self::assertStringContainsString(get_lang('Not validated'), $rows[1]['status']);
    }

    public function testTheReportKeepsFinishedAttemptsAfterTheStartDate(): void
    {
        $t = $this->trio();
        [$a, $b, $c] = $t['exe'];
        $incomplete = $this->exe(['exe_exo_id' => $t['quiz'], 'exe_user_id' => $t['user'][0], 'status' => 'incomplete', 'exe_date' => '2020-01-09 10:00:00']);

        self::assertSame([$a, $b, $c], $this->ids($t['quiz'], $this->conditions(finishedOnly: true)), 'the attempts that are not finished are out');
        self::assertSame([$a, $b], $this->ids($t['quiz'], $this->conditions(finishedOnly: true, after: '2020-01-01 12:00:00')));
        self::assertSame([$b], $this->ids($t['quiz'], $this->conditions(finishedOnly: true, after: '2020-01-02 10:00:00')), 'strictly after');
        self::assertSame([$a, $b, $c, $incomplete], $this->ids($t['quiz']));
        self::assertSame(2, $this->total($t['quiz'], $this->conditions(finishedOnly: true, after: '2020-01-01 12:00:00')));
    }

    // ---------------------------------------------------------------- scoping

    public function testOnlyTheAttemptsOfThatQuizAndCourseAreListed(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $other = $this->quiz();
        $mine = $this->exe(['exe_exo_id' => $quiz]);
        $this->exe(['exe_exo_id' => $other]);
        $this->exe(['exe_exo_id' => $quiz, 'c_id' => 2]);

        self::assertSame([$mine], $this->ids($quiz));
        self::assertSame(1, $this->total($quiz));
    }

    public function testAQuizWithoutALiveLinkInTheCourseHasNoResults(): void
    {
        $this->ctx();
        $deleted = $this->quiz([], [1], '2020-02-02 00:00:00');
        $foreign = $this->quiz([], [2]);
        $unlinked = $this->quiz([], []);
        foreach ([$deleted, $foreign, $unlinked] as $quiz) {
            $this->exe(['exe_exo_id' => $quiz]);
            self::assertSame([], $this->ids($quiz));
            self::assertSame(0, $this->total($quiz));
        }
    }

    public function testAQuizLinkedTwiceInTheCourseCountsAndListsEachAttemptOnce(): void
    {
        $this->ctx();
        $quiz = $this->quiz([], [1, 1]);
        $exe = $this->exe(['exe_exo_id' => $quiz]);

        self::assertSame([$exe], $this->ids($quiz));
        self::assertSame(1, $this->total($quiz), 'the count agrees with the list: an attempt once, whatever the number of live links');
    }

    public function testTheSessionOfTheContextScopesTheAttempts(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $sid = $this->rawSession('scope');
        $other = $this->rawSession('scope_other');
        $base = $this->exe(['exe_exo_id' => $quiz]);
        $inSession = $this->exe(['exe_exo_id' => $quiz, 'session_id' => $sid]);
        $inOther = $this->exe(['exe_exo_id' => $quiz, 'session_id' => $other]);

        self::assertSame([$base], $this->ids($quiz), 'the base course context');
        self::assertSame([$base, $inSession, $inOther], $this->ids($quiz, '', 'exe_id', 'asc', 0, 100, true), 'showSessionField: every session');
        self::assertSame(3, $this->total($quiz, '', true));

        $this->ctx($sid);
        self::assertSame([$inSession], $this->ids($quiz), 'a session context: that session only');
        self::assertSame(1, $this->total($quiz));
    }

    public function testTheBaseCourseSettingShowsTheSessionAttemptsInTheBaseCourse(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $sid = $this->rawSession('base_setting');
        $base = $this->exe(['exe_exo_id' => $quiz]);
        $inSession = $this->exe(['exe_exo_id' => $quiz, 'session_id' => $sid]);
        $this->setSetting('exercise.show_exercise_session_attempts_in_base_course', 'true');

        self::assertSame([$base, $inSession], $this->ids($quiz));
        self::assertSame(2, $this->total($quiz));

        $this->ctx($sid);
        self::assertSame([$inSession], $this->ids($quiz), 'the setting only widens the base course');
    }

    public function testUsersOutOfTheReportsAreLeftOut(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $student = $this->rawUser('status_ok');
        $invitee = $this->rawUser('status_invitee', '', '', INVITEE);
        $anonymous = $this->rawUser('status_anon', '', '', ANONYMOUS);
        $deleted = $this->rawUser('status_deleted', '', '', 5, '', USER_SOFT_DELETED);
        $ok = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $student]);
        foreach ([$invitee, $anonymous, $deleted] as $id) {
            $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $id]);
        }

        self::assertSame([$ok], $this->ids($quiz));
        self::assertSame(1, $this->total($quiz));
    }

    public function testAttemptsOfAUserWithoutAnAccountAreLeftOut(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $user = $this->rawUser('gone');
        $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $user]);
        $this->conn->executeStatement('UPDATE user SET active = ? WHERE id = ?', [USER_SOFT_DELETED, $user]);

        self::assertSame([], $this->ids($quiz));
    }

    // ---------------------------------------------------------------- groups

    public function testGroupFiltersAndTheOneRowPerGroupOfAUser(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $member = $this->rawUser('g_member');
        $twice = $this->rawUser('g_twice');
        $loner = $this->rawUser('g_loner');
        $first = $this->group('eg_group_1');
        $second = $this->group('eg_group_2');
        $this->join($member, $first);
        $this->join($twice, $first);
        $this->join($twice, $second);
        $this->join($loner, $second, 2);
        $exeMember = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $member]);
        $exeTwice = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $twice]);
        $exeLoner = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $loner]);

        self::assertSame([$exeMember, $exeTwice, $exeLoner], $this->ids($quiz, $this->conditions([['group_id', 'eq', 'group_all']])), 'every attempt, once');
        self::assertSame([$exeMember, $exeTwice], $this->ids($quiz, $this->conditions([['group_id', 'eq', (string) $first]])));
        self::assertSame([$exeTwice], $this->ids($quiz, $this->conditions([['group_id', 'eq', (string) $second]])));
        self::assertSame([$exeLoner], $this->ids($quiz, $this->conditions([['group_id', 'eq', 'group_none']])), 'users of no group of the course');
        self::assertSame([$exeMember, $exeTwice], $this->ids($quiz, $this->conditions(toolbarGroup: $first)));
        self::assertSame([$exeLoner], $this->ids($quiz, $this->conditions([], 'AND', ['group_id', 'eq', 'group_none'])), 'the single search rule too');
        self::assertSame([$exeMember, $exeTwice, $exeLoner], $this->ids($quiz, $this->conditions([], 'AND', ['group_id', 'eq', 'group_all'])));
        self::assertSame([$exeMember, $exeTwice], $this->ids($quiz, $this->conditions([], 'AND', ['group_id', 'eq', (string) $first])));
        self::assertSame([$exeMember, $exeTwice], $this->ids($quiz, $this->conditions([['firstname', 'cn', 'First']], toolbarGroup: $first)));
        self::assertSame([$exeMember], $this->ids($quiz, $this->conditions([['group_id', 'eq', (string) $first], ['lastname', 'eq', 'Lastg_member']])));
        self::assertSame(2, $this->total($quiz, $this->conditions([['group_id', 'eq', (string) $first]])));

        $rows = ExerciseLib::get_exam_results_data(0, 100, 'exe_id', 'asc', $quiz, $this->conditions([['group_id', 'eq', (string) $second]]), false, 1, false, true);
        self::assertSame('eg_group_2', $rows[0]['group_name']);
    }

    public function testWithoutAGroupFilterAUserOfSeveralGroupsIsListedOnce(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $twice = $this->rawUser('g_cols');
        $first = $this->group('eg_cols_1');
        $second = $this->group('eg_cols_2');
        $this->join($twice, $first);
        $this->join($twice, $second);
        $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $twice]);

        $rows = ExerciseLib::get_exam_results_data(0, 100, 'exe_id', 'asc', $quiz, '', false, 1, false, true);

        self::assertCount(1, $rows, 'one row, whatever the number of groups of the user');
    }

    public function testGroupFilterLeavesOutUsersWhoseStatusIsIgnoredInReports(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $invitee = $this->rawUser('g_invitee', '', '', INVITEE);
        $group = $this->group('eg_invitee_group');
        $this->join($invitee, $group);
        $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $invitee]);

        self::assertSame([], $this->ids($quiz));
        self::assertSame([], $this->ids($quiz, $this->conditions([['group_id', 'eq', (string) $group]])), 'the group filter ignores the same statuses as the default listing');
        self::assertSame([], $this->ids($quiz, $this->conditions(toolbarGroup: $group)));
        self::assertSame([], $this->ids($quiz, $this->conditions([['group_id', 'eq', 'group_none']])));
        self::assertSame(0, $this->total($quiz, $this->conditions([['group_id', 'eq', (string) $group]])));
    }

    public function testGroupFiltersLeaveOutSoftDeletedUsers(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $member = $this->rawUser('g_live');
        $gone = $this->rawUser('g_gone', '', '', 5, '', USER_SOFT_DELETED);
        $group = $this->group('eg_deleted_group');
        $this->join($member, $group);
        $this->join($gone, $group);
        $exe = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $member]);
        $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $gone]);

        self::assertSame([$exe], $this->ids($quiz, $this->conditions([['group_id', 'eq', (string) $group]])));
        self::assertSame([$exe], $this->ids($quiz, $this->conditions(toolbarGroup: $group)));
    }

    public function testAGroupRuleJoinedByOrTakesPartInTheOr(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $member = $this->rawUser('g_or_member', 'Mia');
        $loner = $this->rawUser('g_or_loner', 'Lou');
        $group = $this->group('eg_or_group');
        $this->join($member, $group);
        $exeMember = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $member]);
        $exeLoner = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $loner]);

        $rules = [['firstname', 'eq', 'Lou'], ['group_id', 'eq', (string) $group]];

        self::assertSame([$exeMember, $exeLoner], $this->ids($quiz, $this->conditions($rules, 'OR')), 'a group rule is one more alternative of the OR');
        self::assertSame(2, $this->total($quiz, $this->conditions($rules, 'OR')));
        self::assertSame([], $this->ids($quiz, $this->conditions($rules, 'AND')), 'joined by AND both must hold');

        $noGroup = [['firstname', 'eq', 'Mia'], ['group_id', 'eq', 'group_none']];
        self::assertSame([$exeMember, $exeLoner], $this->ids($quiz, $this->conditions($noGroup, 'OR')), 'the users of no group are one more alternative');

        $other = $this->group('eg_or_other');
        $notThat = [['firstname', 'eq', 'Lou'], ['group_id', 'ne', (string) $other]];
        self::assertSame([$exeMember, $exeLoner], $this->ids($quiz, $this->conditions($notThat, 'OR')), 'ne takes part like the other operators');

        // An AND-ed group filter next to the OR group keeps restricting
        self::assertSame([$exeMember], $this->ids($quiz, $this->conditions($rules, 'OR', ['group_id', 'eq', (string) $group])));
        self::assertSame([$exeMember], $this->ids($quiz, $this->conditions($rules, 'OR', toolbarGroup: $group)));

        // A single rule is no alternative: it restricts as before
        self::assertSame([$exeMember], $this->ids($quiz, $this->conditions([['group_id', 'eq', (string) $group]], 'OR')));
    }

    public function testOnlyARealOrOfSeveralRulesTestsTheGroupsInsteadOfJoiningThem(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $twice = $this->rawUser('g_real_or', 'Twin');
        $foreign = $this->rawUser('g_real_or_foreign', 'Away');
        $first = $this->group('eg_real_or_1');
        $second = $this->group('eg_real_or_2');
        $this->join($twice, $first);
        $this->join($twice, $second);
        $this->join($foreign, $first, 2);
        $exeTwice = $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $twice]);
        $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $foreign]);
        $anyGroup = ['group_id', 'ne', '0'];

        self::assertCount(2, $this->ids($quiz, $this->conditions([$anyGroup], 'OR')), 'a single rule is no alternative: groups joined, one row per group');
        self::assertCount(2, $this->ids($quiz, $this->conditions([$anyGroup, ['firstname', 'cn', 'Twin']], 'AND')), 'joined by AND the groups are joined');
        self::assertCount(2, $this->ids($quiz, $this->conditions([['group_id', 'eq', 'group_all'], $anyGroup], 'OR')), '"every group" is no alternative');
        self::assertCount(1, $this->ids($quiz, $this->conditions([$anyGroup, ['firstname', 'cn', 'Twin']], 'OR')), 'a real OR tests the groups: one row per attempt');

        // The groups of another course do not count in the OR
        self::assertSame(
            [$exeTwice],
            $this->ids($quiz, $this->conditions([['firstname', 'eq', 'Nobody'], ['group_id', 'eq', (string) $first]], 'OR')),
            'the member of a group of another course is not a member'
        );
    }

    public function testTheCountOfTheGroupRowsAgreesWithTheList(): void
    {
        $this->ctx();
        $quiz = $this->quiz();
        $twice = $this->rawUser('g_cnt');
        $first = $this->group('eg_cnt_1');
        $second = $this->group('eg_cnt_2');
        $this->join($twice, $first);
        $this->join($twice, $second);
        $this->exe(['exe_exo_id' => $quiz, 'exe_user_id' => $twice]);
        $conditions = $this->conditions([['group_id', 'ne', 'group_none']]);

        self::assertCount(2, $this->ids($quiz, $conditions), 'one list row per group of the user');
        self::assertSame(2, $this->total($quiz, $conditions));
    }

    // ---------------------------------------------------------------- who may read

    public function testNonEditorsGetNothingAndAnUnknownCourseIsEmpty(): void
    {
        $quiz = $this->quiz();
        $this->exe(['exe_exo_id' => $quiz]);
        $student = $this->rawUser('plain');
        $this->conn->insert('course_rel_user', ['user_id' => $student, 'c_id' => 1, 'relation_type' => 0, 'status' => STUDENT, 'is_tutor' => 0, 'sort' => 0, 'user_course_cat' => 0, 'progress' => 0]);
        $studentEntity = Container::getEntityManager()->getRepository(User::class)->find($student);
        $this->setContext($studentEntity, $this->getCourse(1));

        self::assertFalse(ExerciseLib::get_exam_results_data(0, 10, 'exe_id', 'asc', $quiz, '', false, 1, false, true));
        self::assertFalse(ExerciseLib::get_exam_results_data(0, 10, null, 'asc', $quiz, '', true, 1, false, true));
        self::assertSame([], ExerciseLib::get_exam_results_data(0, 10, 'exe_id', 'asc', $quiz, '', false, 999999, false, true));
    }

    public function testTheRowsCarryTheColumnsOfTheGrid(): void
    {
        $t = $this->trio();

        $rows = ExerciseLib::get_exam_results_data(0, 10, 'exe_id', 'asc', $t['quiz'], '', false, 1, false, true);

        self::assertCount(3, $rows);
        $row = $rows[0];
        self::assertSame('Cora', $row['firstname']);
        self::assertSame('Alba', $row['lastname']);
        self::assertSame('C3', $row['official_code']);
        self::assertSame((int) $t['user'][0], (int) $row['user_id']);
        self::assertSame((int) $t['exe'][0], (int) $row['exe_id']);
        self::assertSame(2, (int) $row['exe_duration']);
        self::assertSame('10.0.0.9', $row['user_ip']);
        self::assertArrayHasKey('actions', $row);
        self::assertArrayHasKey('lp', $row);
    }

    // ---------------------------------------------------------------- the report of /reporting/admin/exercise-categories

    public function testTheReportOnTheCategoriesListsEachAttemptWithTheScoreOfEachCategory(): void
    {
        $this->ctx();
        $this->setSetting('exercise.exercise_category_report_user_extra_fields', '{"fields":["skype","eg_unknown"]}');
        $quiz = $this->quiz(['title' => 'eg_categories']);
        $questions = [];
        foreach (['eg_first', 'eg_second'] as $position => $title) {
            $this->conn->insert('c_quiz_question_category', ['title' => $title, 'description' => '']);
            $category = (int) $this->conn->lastInsertId();
            $this->conn->insert('c_quiz_question', ['question' => $title, 'ponderation' => 5, 'position' => 0, 'type' => 1, 'level' => 0, 'mandatory' => 0]);
            $question = (int) $this->conn->lastInsertId();
            $this->conn->insert('c_quiz_rel_question', ['quiz_id' => $quiz, 'question_id' => $question, 'question_order' => $position]);
            $this->conn->insert('c_quiz_question_rel_category', ['question_id' => $question, 'category_id' => $category]);
            $answers = [];
            foreach ([1 => 5, 0 => 0] as $correct => $points) {
                $this->conn->insert('c_quiz_answer', ['question_id' => $question, 'answer' => 'a', 'correct' => $correct, 'ponderation' => $points, 'position' => 1]);
                $answers[] = (int) $this->conn->lastInsertId();
            }
            $questions[$question] = ['category_'.$category, $answers];
        }
        $first = $this->rawUser('cat1', 'Bea');
        $second = $this->rawUser('cat2', 'Ada');
        $session = $this->rawSession('without dates');
        $attempts = [
            // The first question right, the second one wrong; and the other way round in a session.
            $this->exe(['exe_user_id' => $first, 'exe_exo_id' => $quiz, 'score' => 5, 'max_score' => 10, 'data_tracking' => implode(',', array_keys($questions))]),
            $this->exe(['exe_user_id' => $second, 'exe_exo_id' => $quiz, 'score' => 5, 'max_score' => 10, 'data_tracking' => implode(',', array_keys($questions)), 'session_id' => $session, 'exe_date' => '2020-03-01 10:00:00']),
        ];
        foreach ($attempts as $index => $attempt) {
            foreach (array_keys($questions) as $position => $question) {
                $right = $index === $position;
                $this->conn->insert('track_e_attempt', [
                    'exe_id' => $attempt,
                    'user_id' => 0 === $index ? $first : $second,
                    'question_id' => $question,
                    'answer' => (string) $questions[$question][1][$right ? 0 : 1],
                    'teacher_comment' => '',
                    'marks' => $right ? 5 : 0,
                    'position' => 0,
                    'tms' => '2020-01-01 10:00:00',
                    'seconds_spent' => 1,
                ]);
            }
        }
        $this->exe(['exe_user_id' => $first, 'exe_exo_id' => $quiz, 'status' => 'incomplete']);
        [$firstKey, $secondKey] = array_column($questions, 0);
        // The report does not depend on the student view that an administrator may have left on.
        ChamiloSession::write('studentview', 'studentview');

        $report = $this->categoryReport(['courseId' => 1, 'exerciseId' => $quiz]);

        $this->assertSame('studentview', ChamiloSession::read('studentview'));
        $this->assertSame(2, $report['total'], 'the unfinished attempt is not listed');
        $this->assertSame(
            ['firstname', 'lastname', 'username', 'skype', 'session', 'session_access_start_date', 'exe_date', 'score', $firstKey, $secondKey],
            array_column($report['columns'], 'key')
        );
        $this->assertSame(['eg_first', 'eg_second'], \array_slice(array_column($report['columns'], 'label'), -2));
        $this->assertSame(['Ada', 'Bea'], array_column($report['items'], 'firstname'));
        $this->assertSame(['eg_without dates', ''], array_column($report['items'], 'session'));
        $this->assertSame(['', ''], array_column($report['items'], 'session_access_start_date'));
        $this->assertStringStartsWith('0 %', $report['items'][0][$firstKey]);
        $this->assertStringStartsWith('100 %', $report['items'][0][$secondKey]);
        $this->assertStringStartsWith('100 %', $report['items'][1][$firstKey]);
        $this->assertStringStartsWith('50 %', $report['items'][1]['score']);

        $this->assertSame(['Bea', 'Ada'], array_column($this->categoryReport(['courseId' => 1, 'exerciseId' => $quiz, 'sort' => 'firstname', 'direction' => 'DESC'])['items'], 'firstname'));
        $this->assertSame(['Ada'], array_column($this->categoryReport(['courseId' => 1, 'exerciseId' => $quiz, 'startDate' => '2020-02-01'])['items'], 'firstname'));

        $file = $this->categoryReport(['courseId' => 1, 'exerciseId' => $quiz], true);
        $this->assertSame(
            ['score_percentage', 'only_score', 'total', $firstKey.'_score_percentage', $firstKey.'_only_score', $firstKey.'_total'],
            \array_slice(array_column($file['columns'], 'key'), 7, 6)
        );
        $this->assertSame(['0', '0', '5'], [$file['items'][0][$firstKey.'_score_percentage'], $file['items'][0][$firstKey.'_only_score'], $file['items'][0][$firstKey.'_total']]);
    }

    /**
     * @param array<string, int|string> $filters
     *
     * @return array<string, mixed>
     */
    private function categoryReport(array $filters, bool $forExport = false): array
    {
        $container = self::getContainer();

        return $container->get(GlobalReportingSectionQueryService::class)->getSection(
            $container->get(GlobalReportingContextResolver::class)->resolve(),
            'exercise-categories',
            $filters,
            $forExport,
        );
    }
}
