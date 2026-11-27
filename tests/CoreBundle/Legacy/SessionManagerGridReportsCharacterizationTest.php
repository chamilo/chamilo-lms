<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Characterization tests of the jqGrid report lists of SessionManager (progress, access overview): every search operator the grid can send, the OR/AND group operator, the single
 * search rule, the sort fields and the paging. Fixtures start with "smgr_".
 *
 * get_session_lp_progress() and get_survey_overview() are not pinned: they fail today with an SQL error
 * (LearnpathList::get_course_lessons() reads c_lp.c_id; the survey answer query reads c_survey_answer.c_id).
 *
 * The grid options are built by gridOptions(): that single method is the contract between model.ajax.php and the
 * library, so the assertions never change when the shape of the options does.
 */
final class SessionManagerGridReportsCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/sessionmanager.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    /**
     * What model.ajax.php hands to the library for a grid request.
     *
     * @param list<array{0: string, 1: string, 2: string}> $rules  [field, operator, value]
     * @param array{0: string, 1: string, 2: string}|null  $search the single search rule
     * @param array{0: string, 1: string}|null             $order  [column, direction]
     * @param array{0: int, 1: int}|null                   $limit  [start, count]
     */
    private function gridOptions(array $rules = [], string $groupOperator = 'AND', ?array $search = null, ?array $order = null, ?array $limit = null): array
    {
        $options = [
            'filters' => array_map(static fn (array $rule): GridFilter => new GridFilter(...$rule), $rules),
            'group_operator' => $groupOperator,
            'search_filter' => null !== $search ? new GridFilter(...$search) : null,
        ];
        if (null !== $order) {
            $options['order'] = $order;
        }
        if (null !== $limit) {
            $options['limit'] = $limit;
        }

        return $options;
    }

    private function sessionCourse(int $sessionId, Course $course): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)',
            [$sessionId, $course->getId()]
        );
    }

    private function sessionCourseUser(int $sessionId, Course $course, User $user, int $status = 0): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$sessionId, $course->getId(), $user->getId(), $status]
        );
    }

    private function learner(string $username, string $firstname, string $lastname): User
    {
        $user = $this->createUser($username);
        $this->conn()->executeStatement(
            'UPDATE user SET firstname = ?, lastname = ? WHERE id = ?',
            [$firstname, $lastname, $user->getId()]
        );

        return $user;
    }

    /**
     * Three learners and a coach in one session: alpha/Ann/Zed, beta/Bob/Yan, gamma/Cyd/Xia.
     *
     * @return array{0: Course, 1: SessionEntity}
     */
    private function classroom(string $tag): array
    {
        $course = $this->createCourse($tag.'_course');
        $session = $this->createSession($tag.'_session');
        $this->sessionCourse($session->getId(), $course);
        foreach ([['alpha', 'Ann', 'Zed'], ['beta', 'Bob', 'Yan'], ['gamma', 'Cyd', 'Xia']] as [$name, $first, $last]) {
            $this->sessionCourseUser($session->getId(), $course, $this->learner($tag.'_'.$name, $first, $last));
        }
        $this->sessionCourseUser($session->getId(), $course, $this->learner($tag.'_coach', 'Cora', 'Wu'), 2);

        return [$course, $session];
    }

    /**
     * @return list<string> the usernames of the report, in order
     */
    private function progressUsers(Course $course, SessionEntity $session, array $options): array
    {
        $rows = SessionManager::get_session_progress($session->getId(), $course->getId(), '', '', $options);

        return array_column($rows, 'username');
    }

    private function names(string $tag, string ...$suffixes): array
    {
        return array_map(static fn (string $suffix): string => $tag.'_'.$suffix, $suffixes);
    }

    /**
     * @dataProvider operatorProvider
     */
    public function testGetSessionProgressSearchOperators(string $operator, string $field, string $value, array $expected): void
    {
        [$course, $session] = $this->classroom('smgr_op');

        $users = $this->progressUsers($course, $session, $this->gridOptions([], 'AND', [$field, $operator, $value], ['username', 'ASC']));

        $this->assertSame($this->names('smgr_op', ...$expected), $users, "$field $operator $value");
    }

    public static function operatorProvider(): iterable
    {
        yield 'eq' => ['eq', 'username', 'smgr_op_beta', ['beta']];

        yield 'ne' => ['ne', 'username', 'smgr_op_beta', ['alpha', 'gamma']];

        yield 'bw' => ['bw', 'username', 'smgr_op_al', ['alpha']];

        yield 'bn' => ['bn', 'username', 'smgr_op_al', ['beta', 'gamma']];

        yield 'ew' => ['ew', 'username', 'ta', ['beta']];

        yield 'en' => ['en', 'username', 'ta', ['alpha', 'gamma']];

        yield 'cn' => ['cn', 'username', 'p_a', ['alpha']];

        yield 'nc' => ['nc', 'username', 'p_a', ['beta', 'gamma']];

        yield 'in' => ['in', 'firstname', 'o', ['beta']];

        yield 'ni' => ['ni', 'firstname', 'o', ['alpha', 'gamma']];

        yield 'lt' => ['lt', 'lastname', 'Yan', ['gamma']];

        yield 'le' => ['le', 'lastname', 'Yan', ['beta', 'gamma']];

        yield 'gt' => ['gt', 'lastname', 'Yan', ['alpha']];

        yield 'ge' => ['ge', 'lastname', 'Yan', ['alpha', 'beta']];

        yield 'email' => ['eq', 'email', 'smgr_op_gamma@example.com', ['gamma']];

        yield 'qualified column' => ['cn', 'u.username', 'gamma', ['gamma']];

        yield 'percent typed by the user stays a wildcard' => ['cn', 'username', 'op_%a', ['alpha', 'beta', 'gamma']];

        yield 'underscore typed by the user stays a wildcard' => ['bw', 'username', 'smgr_o_', ['alpha', 'beta', 'gamma']];

        yield 'quote in the value is only a value' => ['eq', 'username', "x' OR '1'='1", []];
    }

    public function testGetSessionProgressCombinesTheSearchRuleAndTheRulesOfTheGroup(): void
    {
        [$course, $session] = $this->classroom('smgr_grp');
        $order = ['username', 'ASC'];

        $any = $this->progressUsers($course, $session, $this->gridOptions(
            [['username', 'eq', 'smgr_grp_alpha'], ['lastname', 'eq', 'Xia']],
            'OR',
            null,
            $order
        ));
        $this->assertSame($this->names('smgr_grp', 'alpha', 'gamma'), $any, 'OR joins the rules');

        $all = $this->progressUsers($course, $session, $this->gridOptions(
            [['username', 'cn', 'a'], ['lastname', 'eq', 'Xia']],
            'AND',
            null,
            $order
        ));
        $this->assertSame($this->names('smgr_grp', 'gamma'), $all, 'AND joins the rules');

        $withSearch = $this->progressUsers($course, $session, $this->gridOptions(
            [['username', 'eq', 'smgr_grp_alpha'], ['username', 'eq', 'smgr_grp_beta']],
            'OR',
            ['firstname', 'ne', 'Ann'],
            $order
        ));
        $this->assertSame($this->names('smgr_grp', 'beta'), $withSearch, 'the single search rule is AND-ed with the group');

        $searchOnly = $this->progressUsers($course, $session, $this->gridOptions([], 'AND', ['username', 'ew', 'gamma'], $order));
        $this->assertSame($this->names('smgr_grp', 'gamma'), $searchOnly);

        $nothing = $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, $order));
        $this->assertSame($this->names('smgr_grp', 'alpha', 'beta', 'gamma'), $nothing, 'no search: every learner, never the coach');
    }

    public function testGetSessionProgressSortsAndPagesOnTheUserColumns(): void
    {
        [$course, $session] = $this->classroom('smgr_ord');

        foreach ([
            ['username', 'DESC', ['gamma', 'beta', 'alpha']],
            ['firstname', 'ASC', ['alpha', 'beta', 'gamma']],
            ['firstname', 'DESC', ['gamma', 'beta', 'alpha']],
            ['lastname', 'ASC', ['gamma', 'beta', 'alpha']],
            ['lastname', 'DESC', ['alpha', 'beta', 'gamma']],
        ] as [$column, $direction, $expected]) {
            $this->assertSame(
                $this->names('smgr_ord', ...$expected),
                $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, [$column, $direction])),
                "$column $direction"
            );
        }

        $this->assertSame(
            $this->names('smgr_ord', 'beta', 'alpha'),
            $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, ['username', 'DESC'], [1, 2])),
            'offset 1, two rows'
        );
        $this->assertSame(
            $this->names('smgr_ord', 'alpha'),
            $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, ['username', 'ASC'], [0, 1])),
            'first page of one row'
        );
        $this->assertSame(
            [],
            $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, ['username', 'ASC'], [3, 5])),
            'past the last row'
        );
        $this->assertSame(
            $this->names('smgr_ord', 'beta'),
            $this->progressUsers($course, $session, $this->gridOptions([['username', 'ne', 'smgr_ord_alpha']], 'AND', null, ['username', 'ASC'], [0, 1])),
            'filter, then order, then page'
        );
    }

    public function testGetSessionProgressDoesNotMixTheLearnersOfAnotherSessionOrCourse(): void
    {
        [$course, $session] = $this->classroom('smgr_iso');
        [$otherCourse, $otherSession] = $this->classroom('smgr_iso2');
        // A learner of the course in another session.
        $this->sessionCourse($otherSession->getId(), $course);
        $this->sessionCourseUser($otherSession->getId(), $course, $this->learner('smgr_iso_elsewhere', 'Eve', 'Vo'));

        $this->assertSame(
            $this->names('smgr_iso', 'alpha', 'beta', 'gamma'),
            $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, ['username', 'ASC']))
        );
    }

    public function testGetSessionProgressGridRowsKeepTheLearnerColumns(): void
    {
        [$course, $session] = $this->classroom('smgr_row');

        $rows = SessionManager::get_session_progress($session->getId(), $course->getId(), '', '', $this->gridOptions([], 'AND', ['username', 'eq', 'smgr_row_beta']));

        $this->assertCount(1, $rows);
        $this->assertSame('Yan', $rows[0]['lastname']);
        $this->assertSame('Bob', $rows[0]['firstname']);
        $this->assertSame('smgr_row_beta', $rows[0]['username']);
    }

    private function access(Course $course, SessionEntity $session, User $user, string $login): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip)
             VALUES (?, ?, ?, ?, 1, ?, '')",
            [$user->getId(), $course->getId(), $login, $login, $session->getId()]
        );
    }

    /**
     * @return list<string> the usernames of the access overview, in order
     */
    private function overviewUsers(Course $course, SessionEntity $session, array $options): array
    {
        $rows = SessionManager::get_user_data_access_tracking_overview($session->getId(), $course->getId(), 0, '', '', '', $options);

        return array_column($rows, 'username');
    }

    private function accessClassroom(string $tag): array
    {
        [$course, $session] = $this->classroom($tag);
        $days = ['alpha' => '2026-03-01', 'beta' => '2026-03-02', 'gamma' => '2026-03-03'];
        foreach ($days as $name => $day) {
            $user = $this->getEntityManager()->getRepository(User::class)->findOneBy(['username' => $tag.'_'.$name]);
            $this->access($course, $session, $user, $day.' 10:00:00');
        }

        return [$course, $session];
    }

    /**
     * @dataProvider operatorProvider
     */
    public function testGetUserDataAccessTrackingOverviewSearchOperators(string $operator, string $field, string $value, array $expected): void
    {
        [$course, $session] = $this->accessClassroom('smgr_op');

        $users = $this->overviewUsers($course, $session, $this->gridOptions([], 'AND', [$field, $operator, $value], ['logindate', 'ASC']));

        $this->assertSame($this->names('smgr_op', ...$expected), $users, "$field $operator $value");
    }

    public function testGetUserDataAccessTrackingOverviewGroupOperatorsSortAndPaging(): void
    {
        [$course, $session] = $this->accessClassroom('smgr_ao');

        $this->assertSame(
            $this->names('smgr_ao', 'alpha', 'gamma'),
            $this->overviewUsers($course, $session, $this->gridOptions(
                [['username', 'eq', 'smgr_ao_alpha'], ['lastname', 'eq', 'Xia']],
                'OR',
                null,
                ['logindate', 'ASC']
            ))
        );
        $this->assertSame(
            $this->names('smgr_ao', 'gamma'),
            $this->overviewUsers($course, $session, $this->gridOptions(
                [['username', 'cn', 'a'], ['lastname', 'eq', 'Xia']],
                'AND',
                null,
                ['logindate', 'ASC']
            ))
        );
        $this->assertSame(
            $this->names('smgr_ao', 'beta'),
            $this->overviewUsers($course, $session, $this->gridOptions(
                [['username', 'eq', 'smgr_ao_alpha'], ['username', 'eq', 'smgr_ao_beta']],
                'OR',
                ['firstname', 'ne', 'Ann'],
                ['logindate', 'ASC']
            ))
        );

        foreach ([
            ['logindate', 'DESC', ['gamma', 'beta', 'alpha']],
            ['username', 'DESC', ['gamma', 'beta', 'alpha']],
            ['lastname', 'ASC', ['gamma', 'beta', 'alpha']],
            ['firstname', 'DESC', ['gamma', 'beta', 'alpha']],
            ['clicks', 'ASC', ['alpha', 'beta', 'gamma']],
        ] as [$column, $direction, $expected]) {
            $users = $this->overviewUsers($course, $session, $this->gridOptions([], 'AND', null, [$column, $direction]));
            if ('clicks' === $column) {
                sort($users);
            }
            $this->assertSame($this->names('smgr_ao', ...$expected), $users, "$column $direction");
        }

        $this->assertSame(
            $this->names('smgr_ao', 'beta'),
            $this->overviewUsers($course, $session, $this->gridOptions([], 'AND', null, ['logindate', 'ASC'], [1, 1]))
        );
        $this->assertSame(
            $this->names('smgr_ao', 'beta', 'gamma'),
            $this->overviewUsers($course, $session, $this->gridOptions([['username', 'ne', 'smgr_ao_alpha']], 'AND', null, ['logindate', 'ASC'], [0, 5]))
        );
    }

    public function testGetUserDataAccessTrackingOverviewFiltersOnTheStudentAndTheProfile(): void
    {
        [$course, $session] = $this->accessClassroom('smgr_pf');
        $beta = $this->getEntityManager()->getRepository(User::class)->findOneBy(['username' => 'smgr_pf_beta']);
        $this->conn()->executeStatement('UPDATE user SET status = 1 WHERE id = ?', [$beta->getId()]);
        $this->conn()->executeStatement('UPDATE user SET status = 5 WHERE username IN (?, ?)', ['smgr_pf_alpha', 'smgr_pf_gamma']);

        $byProfile = SessionManager::get_user_data_access_tracking_overview($session->getId(), $course->getId(), 0, 1);
        $this->assertSame(['smgr_pf_beta'], array_column($byProfile, 'username'));

        $byStudent = SessionManager::get_user_data_access_tracking_overview($session->getId(), $course->getId(), $beta->getId());
        $this->assertSame(['smgr_pf_beta'], array_column($byStudent, 'username'));

        $both = SessionManager::get_user_data_access_tracking_overview($session->getId(), $course->getId(), $beta->getId(), 5);
        $this->assertSame([], $both);
    }

    public function testTheReportListsRejectSqlFragmentsAndUnknownColumns(): void
    {
        [$course, $session] = $this->classroom('smgr_rj');

        foreach (['where' => ' 1 = 1 AND username = 1', 'order' => 'username DESC', 'limit' => '0 , 5'] as $key => $fragment) {
            try {
                SessionManager::get_session_progress($session->getId(), $course->getId(), '', '', [$key => $fragment]);
                $this->fail("A string $key must not reach the SQL");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        SessionManager::get_session_progress($session->getId(), $course->getId(), '', '', $this->gridOptions([['password', 'cn', 'x']]));
    }

    public function testAnUnknownSortColumnFallsBackToTheDefaultOne(): void
    {
        [$course, $session] = $this->classroom('smgr_fb');

        $this->assertSame(
            $this->names('smgr_fb', 'alpha', 'beta', 'gamma'),
            $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, ['total', 'ASC'])),
            'the grid also offers progress columns that are not SQL columns: sort by username instead'
        );
        $this->assertSame(
            $this->names('smgr_fb', 'alpha', 'beta', 'gamma'),
            $this->progressUsers($course, $session, $this->gridOptions([], 'AND', null, ['username', 'sideways'])),
            'an invalid direction means ASC'
        );
    }
}
