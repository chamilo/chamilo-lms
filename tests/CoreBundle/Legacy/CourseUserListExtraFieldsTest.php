<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * CourseManager::getUserListFromCourseId() (and its wrappers get_user_list_from_course_code() and
 * get_count_user_list_from_course_code()): the users of a course or of the courses of a session, with the user
 * extra field rules of the reports grid, the keyword, the order, the page, the counts and the row shapes.
 * CourseManagerCharacterizationTest pins the plain relations; this file pins what goes through the grid options,
 * the order and the limit, and what a joined value row does to the rows.
 *
 * Every call goes through users(), the one place that knows the shape of the arguments (limit, order, options).
 */
class CourseUserListExtraFieldsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    private array $savedRequest = [];

    /**
     * @var array<string, int> extra field ids by key (text, select, tag)
     */
    private array $f = [];

    /**
     * @var array<string, int> users by key
     */
    private array $u = [];

    /**
     * @var array<string, int> courses by key
     */
    private array $c = [];

    /**
     * @var array<string, int> sessions by key
     */
    private array $s = [];

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => 1]);
        $httpSession->set('access_url_id', 1);
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setSession($httpSession);
        Container::setRequest($request);
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $_GET = [];
        $this->savedRequest = $_REQUEST;
        $_REQUEST = [];

        // model.ajax.php is a script that runs when included: the grid functions are extracted from its source
        if (!\function_exists('getUserReportGridOptions')) {
            $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
            $uses = 'use Chamilo\CoreBundle\Helpers\GridFilter; use Chamilo\CoreBundle\Helpers\ExtraFieldFilter; ';
            $start = strpos($source, "/**\n * The options of the user report lists");
            $end = strpos($source, '// If there is no search request sent by jqgrid');
            $this->assertNotFalse($start);
            $this->assertNotFalse($end);
            eval($uses.substr($source, $start, $end - $start));
        }

        require_once __DIR__.'/../../../public/main/work/work.lib.php';
    }

    protected function tearDown(): void
    {
        $_REQUEST = $this->savedRequest;
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------ relations

    public function testACourseListsItsStudentsAndTeachersButNotTheHrOrTheDeleted(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->names($this->users(['code' => 'c1'])), 'rrhh, soft deleted and other courses are out; inactive stays');
        $this->assertSame(['ann', 'bob', 'dan', 'eve'], $this->names($this->users(['code' => 'c1', 'status' => STUDENT])));
        $this->assertSame(['cat'], $this->names($this->users(['code' => 'c1', 'status' => COURSEMANAGER])));
        $this->assertSame(5, $this->users(['code' => 'c1', 'count' => true]));
        $this->assertSame(4, $this->users(['code' => 'c1', 'count' => true, 'status' => STUDENT]));
        $this->assertSame(['ann'], $this->names($this->users(['code' => 'c2'])));
    }

    public function testTheActiveFilter(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob', 'cat', 'dan'], $this->names($this->users(['code' => 'c1', 'active' => true])));
        $this->assertSame(['eve'], $this->names($this->users(['code' => 'c1', 'active' => false])));
        $this->assertSame(1, $this->users(['code' => 'c1', 'active' => false, 'count' => true]));
    }

    public function testTheKeywordIsALikeOnTheNamesWithoutAddedWildcards(): void
    {
        $this->fixtures();

        $this->assertSame(['ann'], $this->names($this->users(['code' => 'c1', 'keyword' => $this->username('ann')])), 'username');
        $this->assertSame(['bob'], $this->names($this->users(['code' => 'c1', 'keyword' => 'Fbob'])), 'firstname');
        $this->assertSame(['cat'], $this->names($this->users(['code' => 'c1', 'keyword' => 'Lcat'])), 'lastname');
        $this->assertSame([], $this->names($this->users(['code' => 'c1', 'keyword' => 'Fan'])), 'no implicit wildcards');
        $this->assertSame(['ann', 'dan'], $this->names($this->users(['code' => 'c1', 'keyword' => '%an%'])), 'a typed % is a wildcard');
        $this->assertSame([], $this->names($this->users(['code' => 'c1', 'keyword' => "x' OR '1'='1"])));
        $this->assertCount(5, $this->users(['code' => 'c1', 'keyword' => '0']), 'keyword 0 is empty()');
    }

    public function testTheUserIdListAndTheCourseListAreOnlyFilters(): void
    {
        $this->fixtures();

        $this->assertSame(['bob', 'dan'], $this->names($this->users(['code' => 'c1', 'userIds' => [$this->u['bob'], $this->u['dan'], $this->u['gus'], 0]])));
        $this->assertSame(['ann'], $this->names($this->users(['userIds' => [$this->u['ann']], 'count' => false, 'code' => 'c2'])));
        // Without a course: every course of the users of the list, one row per user (the last course wins)
        $rows = $this->users(['userIds' => [$this->u['ann'], $this->u['bob']]]);
        $this->assertSame(['ann', 'bob'], $this->names($rows));
        $this->assertSame(5, $this->users(['userIds' => [$this->u['ann'], $this->u['bob']], 'count' => true]), 'the count has one row per user and course');
    }

    public function testTheCourseIdsListFiltersByNumbersNotByCodes(): void
    {
        $this->fixtures();

        // The wrapper hands the "course code list" to the course ids list: only numbers can match
        $this->assertSame([], $this->names($this->users(['userIds' => [$this->u['ann']], 'courses' => ['C1CODE']])), 'PINNED QUIRK: codes are cast to 0');
        $this->assertSame(['ann'], $this->names($this->users(['userIds' => [$this->u['ann']], 'courses' => [$this->c['c2']]])));
        // In a session the list is not used at all
        $this->assertSame(['ann'], $this->names($this->users(['sessions' => [$this->s['s1']], 'userIds' => [$this->u['ann']], 'courses' => ['nonsense']])));
    }

    public function testASessionListsItsCourseUsersAndTheBaseCourseMembersAreNot(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob', 'zed'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s1']])));
        $this->assertSame(['ann', 'zed'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s1'], 'status' => 0])));
        $this->assertSame(['bob'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s1'], 'status' => 2])));
        $this->assertSame(3, $this->users(['code' => 'c1', 'session' => $this->s['s1'], 'count' => true]));
        $this->assertSame(1, $this->users(['code' => 'c1', 'session' => $this->s['s1'], 'count' => true, 'status' => 2]));
        // The course of the session must be the course asked
        $this->assertSame([], $this->names($this->users(['code' => 'c2', 'session' => $this->s['s1']])));
        // Inactive users stay, soft deleted ones go, in a session too
        $this->assertSame(['ann', 'bob', 'eve'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s2']])));
        $this->assertSame(['eve'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s2'], 'active' => false])));
    }

    public function testASessionListIsOneRowPerUserButTheCountHasOneRowPerCourseAndSession(): void
    {
        $this->fixtures();

        $list = [$this->s['s1'], $this->s['s2']];
        // ann is in c1 of s1 and in c1 and c2 of s2: three (user, course, session) rows
        $rows = $this->users(['sessions' => $list, 'userIds' => [$this->u['ann']]]);
        $this->assertSame(['ann'], $this->names($rows), 'keyed by user: the last row wins');
        $this->assertSame(3, $this->users(['sessions' => $list, 'userIds' => [$this->u['ann']], 'count' => true]));
        $this->assertSame(1, $this->users(['sessions' => [$this->s['s1']], 'userIds' => [$this->u['ann']], 'count' => true]));
        // Without a course: all the courses of the session
        $this->assertSame(['ann', 'bob', 'zed'], $this->names($this->users(['session' => $this->s['s1']])));
    }

    // ------------------------------------------------------------------------------------------ access url

    public function testAUserOfAnotherUrlIsHiddenOnlyWhenTheSecondUrlExists(): void
    {
        $this->fixtures();
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve', 'zed'], $this->names($this->users(['code' => 'c3'])), 'one URL: no scoping');

        $this->conn()->executeStatement(
            "INSERT INTO access_url (url, description, active, created_by, tms, lft, rgt, lvl, tree_root, limit_courses, limit_active_courses, limit_sessions, limit_users, limit_teachers, limit_disk_space, email, is_login_only)
             VALUES ('http://cu-other-url.example/', '', 1, 1, NOW(), 1, 2, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0)"
        );
        $this->assertTrue(api_get_multiple_access_url());

        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->names($this->users(['code' => 'c3'])), 'zed is on another URL only');
        $this->assertSame(5, $this->users(['code' => 'c3', 'count' => true]));
        $this->assertSame(['ann', 'bob'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s1']])));
        $this->assertSame(['ann'], $this->names($this->users(['sessions' => [$this->s['s1']], 'userIds' => [$this->u['ann'], $this->u['zed']]])));
    }

    // ------------------------------------------------------------------------------------------ order, limit

    public function testTheDefaultOrderIsLastnameThenFirstname(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE user SET lastname = ? WHERE id IN (?, ?)', ['Same', $this->u['ann'], $this->u['bob']]);
        $this->conn()->executeStatement('UPDATE user SET firstname = ? WHERE id = ?', ['A', $this->u['bob']]);
        $this->conn()->executeStatement('UPDATE user SET firstname = ? WHERE id = ?', ['B', $this->u['ann']]);

        $names = $this->names($this->users(['code' => 'c1']));
        // The platform language decides which name leads: firstname (western order) or lastname
        $this->assertSame(
            api_is_western_name_order() ? ['bob', 'ann', 'cat', 'dan', 'eve'] : ['cat', 'dan', 'eve', 'bob', 'ann'],
            $names
        );
    }

    public function testOrderByAColumnInBothDirections(): void
    {
        $this->fixtures();

        $this->assertSame(['eve', 'dan', 'cat', 'bob', 'ann'], $this->order(['code' => 'c1', 'order' => ['username' => 'DESC']]));
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->order(['code' => 'c1', 'order' => ['username' => 'ASC']]));
        $this->assertSame(['eve', 'dan', 'cat', 'bob', 'ann'], $this->order(['code' => 'c1', 'order' => ['email' => 'DESC']]));
        $this->assertSame(['eve', 'ann', 'bob', 'cat', 'dan'], $this->order(['code' => 'c1', 'order' => ['official_code' => 'ASC', 'username' => 'ASC']]));
        $this->assertSame(['eve', 'dan', 'cat', 'bob', 'ann'], $this->order(['code' => 'c1', 'order' => ['lastname' => 'DESC', 'firstname' => 'DESC']]));
        $this->assertSame(['eve', 'dan', 'cat', 'bob'], \array_slice($this->order(['code' => 'c1', 'order' => ['firstname' => 'DESC']]), 0, 4));
        $this->assertSame(['ann', 'bob', 'zed'], $this->order(['code' => 'c1', 'session' => $this->s['s1'], 'order' => ['username' => 'ASC']]));
        $this->assertSame(['zed', 'bob', 'ann'], $this->order(['code' => 'c1', 'session' => $this->s['s1'], 'order' => ['username' => 'DESC']]));
    }

    public function testOrderByTheCourseTitleOfTheReportGrid(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['Zebra course', $this->c['c1']]);
        $this->conn()->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['Alpha course', $this->c['c2']]);

        // ann is in both: the rows are one per user, so look at a user list of two users in different courses
        $this->conn()->executeStatement('DELETE FROM course_rel_user WHERE user_id = ? AND c_id = ?', [$this->u['ann'], $this->c['c1']]);
        $this->assertSame(['ann', 'bob'], $this->order(['userIds' => [$this->u['ann'], $this->u['bob']], 'order' => ['title' => 'ASC']]));
        $this->assertSame(['bob', 'ann'], $this->order(['userIds' => [$this->u['ann'], $this->u['bob']], 'order' => ['title' => 'DESC']]));
        $this->assertSame(
            ['ann', 'bob'],
            $this->order(['sessions' => [$this->s['s1'], $this->s['s2']], 'userIds' => [$this->u['ann'], $this->u['bob']], 'order' => ['title' => 'ASC']]),
            'in a session: the title is the one of the course'
        );
    }

    public function testLimitAndOffset(): void
    {
        $this->fixtures();
        $page = fn (int $start, int $count) => $this->order(['code' => 'c1', 'order' => ['username' => 'ASC'], 'limit' => [$start, $count]]);

        $this->assertSame(['ann', 'bob'], $page(0, 2));
        $this->assertSame(['bob', 'cat'], $page(1, 2));
        $this->assertSame(['eve'], $page(4, 10));
        $this->assertSame([], $page(9, 10));
        $this->assertSame([], $page(0, 0), 'a page of 0 rows is empty');
        $this->assertSame(['bob'], $this->order(['code' => 'c1', 'session' => $this->s['s1'], 'order' => ['username' => 'ASC'], 'limit' => [1, 1]]));
        // The count keeps the page of its own call (callers pass none)
        $this->assertSame(5, $this->users(['code' => 'c1', 'count' => true]));
    }

    // ------------------------------------------------------------------------------------------ extra fields

    public function testATextFieldKeepsTheUsersWhoseValueMatches(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob'], $this->names($this->users($this->extra([['text', 'cn', 'red']]))));
        $this->assertSame(['ann'], $this->names($this->users($this->extra([['text', 'eq', 'red']]))));
        $this->assertSame(['cat'], $this->names($this->users($this->extra([['text', 'bw', '10']]))));
        $this->assertSame(['bob', 'cat', 'dan'], $this->names($this->users($this->extra([['text', 'ne', 'red']]))), 'ne');
        $this->assertSame(['bob'], $this->names($this->users($this->extra([['text', 'ew', 'blue']]))));
        $this->assertSame([], $this->names($this->users($this->extra([['text', 'cn', 'zzz']]))));
        // eve has no value row: the INNER JOIN drops her even for a "not" operator
        $this->assertSame(['ann', 'bob', 'cat', 'dan'], $this->names($this->users($this->extra([['text', 'nc', 'zzz']]))));
        // The count has one row per user and course (ann is in three courses, bob in two), the list one per user
        $this->assertSame(5, $this->users($this->extra([['text', 'cn', 'red']], [], 'AND', ['count' => true])));
    }

    public function testSeveralValuesKeepTheSubstringMatch(): void
    {
        $this->fixtures();

        $this->assertSame(['cat', 'dan'], $this->names($this->users($this->extra([['text', 'cn', ['1', 'zzz']]]))));
        $this->assertSame(['ann', 'bob'], $this->names($this->users($this->extra([['text', 'cn', ['red', 'blue']]]))));
    }

    public function testASelectFieldIsComparedThroughItsOptions(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'cat'], $this->names($this->users($this->extra([['select', 'eq', 'o1']]))));
        $this->assertSame(['bob'], $this->names($this->users($this->extra([['select', 'ne', 'o1']]))), 'dan stores a value that is not an option: invisible');
        $this->assertSame(['ann', 'bob', 'cat'], $this->names($this->users($this->extra([['select', 'bw', 'o']]))));
    }

    public function testTagsAreOrAndSubstring(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob'], $this->names($this->users($this->extra([], ['ph']))));
        $this->assertSame(['ann', 'dan'], $this->names($this->users($this->extra([], ['js', 'java']))), 'OR across tags');
        $this->assertSame([], $this->names($this->users($this->extra([], ['zzz']))));
        $this->assertSame(['ann', 'bob'], $this->names($this->users($this->extra([], ['p', 'ph']))));
        // The joined tag rows do not count: ann in three courses, bob in two
        $this->assertSame(5, $this->users($this->extra([], ['p', 'ph'], 'AND', ['count' => true])));
    }

    public function testSeveralRulesAreAnded(): void
    {
        $this->fixtures();

        $this->assertSame(['ann'], $this->names($this->users($this->extra([['text', 'cn', 'red'], ['select', 'eq', 'o1']]))));
        $this->assertSame(['ann'], $this->names($this->users($this->extra([['text', 'cn', 'red'], ['select', 'eq', 'o1']], ['js']))));
        $this->assertSame(['bob'], $this->names($this->users($this->extra([['text', 'cn', 'dark']], ['php']))));
    }

    public function testExtraFieldsCombineWithTheCourseTheSessionTheOrderAndThePage(): void
    {
        $this->fixtures();

        $this->assertSame(['ann'], $this->names($this->users($this->extra([['text', 'cn', 'red']], [], 'AND', ['code' => 'c2']))));
        $this->assertSame(['ann', 'bob'], $this->names($this->users($this->extra([['text', 'cn', 'red']], [], 'AND', ['session' => $this->s['s1']]))));
        $this->assertSame(['bob', 'ann'], $this->order($this->extra([['text', 'cn', 'red']], [], 'AND', ['order' => ['username' => 'DESC']])));
        // The page is cut on the rows of the users and their courses (ann has three), not on the users
        $this->assertSame(['ann'], $this->order($this->extra([['text', 'cn', 'red']], [], 'AND', ['order' => ['username' => 'ASC'], 'limit' => [1, 1]])));
        $this->assertSame(['bob'], $this->order($this->extra([['text', 'cn', 'red']], [], 'AND', ['order' => ['username' => 'ASC'], 'limit' => [3, 1]])));
        $this->assertSame(['ann'], $this->names($this->users($this->extra([['text', 'cn', 'red']], [], 'AND', ['keyword' => $this->username('ann')]))));
    }

    public function testInjectionInTheFilterValuesIsOnlyData(): void
    {
        $this->fixtures();

        $this->assertSame([], $this->names($this->users($this->extra([['text', 'cn', "x' OR 1=1 -- "]]))));
        $this->assertSame([], $this->names($this->users($this->extra([], ['"; DROP TABLE tag; --']))));
        $this->assertCount(5, $this->users(['code' => 'c1']));
    }

    public function testAUserWithSeveralMatchingValueRowsIsListedAndCountedOnce(): void
    {
        $this->fixtures();

        // ann has the tags js and php, both match: the join repeats ann
        $options = $this->extra([], ['js', 'php']);
        $this->assertSame(['ann', 'bob'], $this->names($this->users($options)));
        // The count and the pages are on the (user, course) rows, not on the joined tag rows
        $this->assertSame(5, $this->users($this->extra([], ['js', 'php'], 'AND', ['count' => true])));
        $this->assertSame(['ann'], $this->order($this->extra([], ['js', 'php'], 'AND', ['order' => ['username' => 'ASC'], 'limit' => [0, 1]])));
        $this->assertSame(['ann'], $this->order($this->extra([], ['js', 'php'], 'AND', ['order' => ['username' => 'ASC'], 'limit' => [1, 1]])), 'ann is repeated: the second page is ann again');
        // two value rows of the same text field for one user
        $this->value($this->f['text'], $this->u['ann'], 'red again');
        $this->assertSame(['ann', 'bob'], $this->names($this->users($this->extra([['text', 'cn', 'red']]))));
        $this->assertSame(5, $this->users($this->extra([['text', 'cn', 'red']], [], 'AND', ['count' => true])), 'the second value row does not repeat the courses of ann');
    }

    public function testAColumnRuleOfTheGridFiltersTheUsers(): void
    {
        $this->fixtures();

        $this->assertSame(['bob'], $this->names($this->users($this->extra([], [], 'AND', [], [['email', 'eq', $this->email('bob')]]))));
        $this->assertSame(['ann', 'dan'], $this->names($this->users($this->extra([], [], 'AND', [], [['lastname', 'ew', 'n']]))));
        $this->assertSame(['ann'], $this->names($this->users($this->extra([['text', 'cn', 'red']], [], 'AND', [], [['lastname', 'bw', 'La']]))));
        $this->assertSame(5, $this->users($this->extra([], [], 'AND', ['count' => true], [['lastname', 'ew', 'n']])), 'ann: three courses, dan: two');
    }

    public function testSqlIsNoLongerAcceptedInTheOptionsTheOrderOrTheLimit(): void
    {
        $this->fixtures();

        foreach ([
            ['options' => ['where' => ' 1 = 1 ']],
            ['options' => ['extra' => [['id' => 1]]]],
            ['options' => ['order' => 'user.id']],
            ['options' => ['limit' => '1']],
            ['options' => ['extra_filters' => ['not a filter']]],
            ['options' => ['filters' => ['not a filter']]],
            ['options' => ['search_filter' => 'not a filter']],
            ['limit' => 'LIMIT 1, 1'],
            ['order' => 'ORDER BY user.id'],
            ['order' => 'user.id; DROP TABLE user'],
            ['order' => ['id; DROP TABLE user' => 'ASC']],
            ['order' => ['password' => 'ASC']],
            ['order' => ['user.username' => 'ASC']],
        ] as $arguments) {
            try {
                $this->users(['code' => 'c1'] + $arguments);
                $this->fail('SQL must be refused: '.json_encode($arguments));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        // Empty legacy options are no options
        $this->assertCount(5, $this->users(['code' => 'c1', 'options' => ['where' => '', 'extra' => [], 'order' => '', 'limit' => '']]));
        // A column name is a sort, with or without the table, ascending
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->order(['code' => 'c1', 'order' => 'username']));
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->order(['code' => 'c1', 'order' => 'user.username']));
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->order(['code' => 'c1', 'order' => '']));
    }

    public function testAnUnknownDirectionIsAscendingAndAnInvalidLimitIsClamped(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->order(['code' => 'c1', 'order' => ['username' => 'sideways']]));
        $this->assertSame(['eve', 'dan', 'cat', 'bob', 'ann'], $this->order(['code' => 'c1', 'order' => ['username' => 'desc']]));
        $this->assertSame(['ann', 'bob'], $this->order(['code' => 'c1', 'order' => ['username' => 'ASC'], 'limit' => [-5, 2]]));
        $this->assertSame([], $this->order(['code' => 'c1', 'order' => ['username' => 'ASC'], 'limit' => [0, -3]]));
    }

    public function testTheRulesOfTheGridAreOneGroupOfColumnsAndExtraFields(): void
    {
        $this->fixtures();

        // OR: ann by the column, bob and ann by the text: the extra rule needs a value row (eve and the others without one are out)
        $options = $this->extra([['text', 'eq', 'red']], [], 'OR', [], [['lastname', 'eq', 'Lcat']]);
        $this->assertSame(['ann', 'cat'], $this->names($this->users($options)), 'a user with the column OR the value');
        $options = $this->extra([['text', 'eq', 'red']], [], 'AND', [], [['lastname', 'eq', 'Lcat']]);
        $this->assertSame([], $this->names($this->users($options)));
        $options = $this->extra([['text', 'eq', 'red']], [], 'AND', [], [['lastname', 'eq', 'Lann']]);
        $this->assertSame(['ann'], $this->names($this->users($options)));
        // The group operator is AND or OR, anything else is AND
        $options = $this->extra([['text', 'eq', 'red']], [], 'OR', [], [['lastname', 'eq', 'Lcat']]);
        $options['options']['group_operator'] = 'AND; DROP TABLE user';
        $this->assertSame([], $this->names($this->users($options)));
    }

    public function testTheSingleSearchOfTheGridIsAndedWithTheRules(): void
    {
        $this->fixtures();

        $options = $this->extra([['text', 'cn', 'red']], [], 'OR');
        $options['options']['search_filter'] = new GridFilter('lastname', 'eq', 'Lbob');
        $this->assertSame(['bob'], $this->names($this->users($options)));
        $options['options']['search_filter'] = new GridFilter('lastname', 'eq', 'Lcat');
        $this->assertSame([], $this->names($this->users($options)), 'cat does not match the rule');
        $options['options']['filters'] = [];
        $options['options']['extra_filters'] = [];
        $this->assertSame(['cat'], $this->names($this->users($options)), 'alone it is the filter');
    }

    public function testTheSearchRuleMayBeOnAnyAllowedColumnAndAnEmptyFieldIsNoRule(): void
    {
        $this->fixtures();

        foreach (['email' => $this->email('bob'), 'firstname' => 'Fbob', 'username' => $this->username('bob'), 'official_code' => 'B2'] as $column => $value) {
            $options = ['options' => ['search_filter' => new GridFilter($column, 'eq', $value)]];
            $this->assertContains('bob', $this->names($this->users(['code' => 'c1'] + $options)), $column);
            $this->assertNotContains('ann', $this->names($this->users(['code' => 'c1'] + $options)), $column);
        }
        $options = ['options' => ['filters' => [new GridFilter('', 'eq', 'x')]]];
        $this->assertCount(5, $this->users(['code' => 'c1'] + $options), 'a rule without a field is ignored');
    }

    public function testTiesAreBrokenByUserCourseAndSession(): void
    {
        $this->fixtures();

        // Same names: the older user first, in both directions of the name sort
        $this->conn()->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id IN (?, ?)', ['Same', 'Same', $this->u['ann'], $this->u['bob']]);
        $this->assertSame(['ann', 'bob'], \array_slice($this->order(['code' => 'c1', 'order' => ['lastname' => 'ASC', 'firstname' => 'ASC']]), 3, 2));
        $this->assertSame(['ann', 'bob'], \array_slice($this->order(['code' => 'c1', 'order' => ['lastname' => 'DESC', 'firstname' => 'DESC']]), 0, 2));

        // One user in several courses: the first row is the course with the lowest id, and so on in a page
        $page = fn (int $start) => $this->users(['userIds' => [$this->u['ann']], 'order' => ['username' => 'ASC'], 'limit' => [$start, 1]]);
        foreach ([0 => 'c1', 1 => 'c2', 2 => 'c3'] as $start => $course) {
            $this->assertSame($this->c[$course], (int) $page($start)[$this->u['ann']]['c_id'], 'row '.$start);
        }
        // One user in several sessions of the same course: the lowest session first
        $sessionPage = fn (int $start) => $this->users(['sessions' => [$this->s['s2'], $this->s['s1']], 'userIds' => [$this->u['ann']], 'order' => ['username' => 'ASC'], 'limit' => [$start, 1]]);
        $this->assertSame([$this->s['s1'], $this->s['s2'], $this->s['s2']], [(int) $sessionPage(0)[$this->u['ann']]['session_id'], (int) $sessionPage(1)[$this->u['ann']]['session_id'], (int) $sessionPage(2)[$this->u['ann']]['session_id']]);
        $this->assertSame([$this->c['c1'], $this->c['c1'], $this->c['c2']], [(int) $sessionPage(0)[$this->u['ann']]['c_id'], (int) $sessionPage(1)[$this->u['ann']]['c_id'], (int) $sessionPage(2)[$this->u['ann']]['c_id']]);
    }

    public function testTheGridRequestIgnoresMalformedRulesAndKeepsSafeSearchFields(): void
    {
        $this->fixtures();

        $_REQUEST = ['_search' => 'true', 'searchField' => 'lastname; DROP', 'searchOper' => 'eq', 'searchString' => 'x'];
        $this->assertEquals(new GridFilter('lastnameDROP', 'eq', 'x'), getUserReportGridOptions()['search_filter']);

        $textField = 'extra_textfx'.$this->seq;
        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'AND', 'rules' => [
            'not a rule',
            ['field' => $textField, 'op' => 'cn'],
            ['field' => $textField, 'op' => 'cn', 'data' => []],
            ['field' => $textField, 'op' => 'cn', 'data' => [['nested']]],
            ['field' => 'email', 'op' => 'eq'],
        ]])];
        $options = getUserReportGridOptions();
        $this->assertSame([], $options['extra_filters']);
        $this->assertSame([], $options['filters']);

        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'OR'])];
        $this->assertSame(['filters' => [], 'extra_filters' => [], 'group_operator' => 'OR', 'search_filter' => null], getUserReportGridOptions());
        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'OR', 'rules' => 'x'])];
        $this->assertSame([], getUserReportGridOptions()['filters']);
    }

    public function testTheWorkUserListSortsOnTheNamesOnly(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', ['Zzz', 'Zzz', $this->u['ann']]);
        $names = fn (array $ids): array => array_map(
            fn (int $id): string => $this->short((string) $this->conn()->fetchOne('SELECT username FROM user WHERE id = ?', [$id])),
            array_map('intval', $ids)
        );

        $this->assertSame(['bob', 'dan', 'eve', 'ann'], $names(getWorkUserList($this->code('c1'), 0, 0, 0, 0, 'username', 'asc')), 'username is not a sort column: the default order');
        $this->assertSame(['ann', 'eve', 'dan', 'bob'], $names(getWorkUserList($this->code('c1'), 0, 0, 0, 0, 'lastname', 'desc')));
    }

    public function testAColumnOutsideTheAllowlistIsRefused(): void
    {
        $this->fixtures();

        foreach (['password', 'id', 'title', 'username; DROP TABLE user', 'user.username'] as $column) {
            try {
                $this->users($this->extra([], [], 'AND', [], [[$column, 'eq', 'x']]));
                $this->fail($column);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertCount(6, $this->users(['code' => 'c3']), 'nothing was dropped');
    }

    public function testAnExtraFieldRuleOfAnotherFieldDoesNotMatchTheValuesOfThisOne(): void
    {
        $this->fixtures();

        // The second text field has a value "red" for dan only: the first field is not involved
        $other = $this->field('other'.$this->seq, 1);
        $this->value($other, $this->u['dan'], 'red');
        $filters = [new ExtraFieldFilter($other, ExtraFieldFilter::VALUE, 'cn', ['red'])];
        $this->assertSame(['dan'], $this->names($this->users(['userIds' => array_values($this->u), 'options' => ['extra_filters' => $filters]])));
    }

    public function testEdgesOfTheArguments(): void
    {
        $this->fixtures();

        // An empty string limit is no limit (the attendance lists pass ''), a status 0 is a status in a course too
        $this->assertCount(5, $this->users(['code' => 'c1', 'limit' => '']));
        $this->assertSame([], $this->users(['code' => 'c1', 'status' => 0]));
        $this->assertSame(['ann', 'zed'], $this->names($this->users(['code' => 'c1', 'session' => $this->s['s1'], 'status' => 0])));
        // A lower case group operator is an operator
        $options = $this->extra([['text', 'eq', 'red']], [], 'or', [], [['lastname', 'eq', 'Lcat']]);
        $this->assertSame(['ann', 'cat'], $this->names($this->users($options)));
    }

    public function testAUserRegisteredOnlyOnAnotherUrlIsHidden(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement(
            "INSERT INTO access_url (url, description, active, created_by, tms, lft, rgt, lvl, tree_root, limit_courses, limit_active_courses, limit_sessions, limit_users, limit_teachers, limit_disk_space, email, is_login_only)
             VALUES ('http://cu-other-url2.example/', '', 1, 1, NOW(), 1, 2, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0)"
        );
        $other = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)', [$other, $this->u['zed']]);

        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->names($this->users(['code' => 'c3'])));
        $this->assertSame(5, $this->users(['code' => 'c3', 'count' => true]));
    }

    // ------------------------------------------------------------------------------------------ callers

    public function testTheGridRequestBecomesStructuredOptions(): void
    {
        $this->fixtures();
        $_REQUEST = [];
        $this->assertSame(
            ['filters' => [], 'extra_filters' => [], 'group_operator' => 'AND', 'search_filter' => null],
            getUserReportGridOptions(),
            'no search, no rule'
        );

        $double = $this->field('doublefx'.$this->seq, 8);
        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'or', 'rules' => [
            ['field' => 'extra_textfx'.$this->seq, 'op' => 'cn', 'data' => 'red'],
            ['field' => 'extra_selectfx'.$this->seq, 'op' => 'eq', 'data' => 'o1'],
            ['field' => 'extra_tagfx'.$this->seq, 'op' => 'cn', 'data' => ['js', 'php']],
            ['field' => 'extra_doublefx'.$this->seq, 'op' => 'eq', 'data' => '5#6'],
            ['field' => 'extra_doublefx'.$this->seq.'_second', 'op' => 'eq', 'data' => '7'],
            ['field' => 'extra_nothingfx', 'op' => 'cn', 'data' => 'x'],
            ['field' => 'extra_textfx'.$this->seq, 'op' => 'cn', 'data' => -1],
            ['field' => 'extra_access_start_date', 'op' => 'ge', 'data' => '2020-01-01'],
            ['field' => 'email', 'op' => 'cn', 'data' => 'x@y'],
            ['field' => 'lastname', 'op' => 'cn', 'data' => '-1'],
            ['field' => 'lastname', 'op' => 'cn', 'data' => ['a']],
            ['field' => 'user; DROP', 'op' => 'cn', 'data' => 'a'],
            ['field' => '', 'op' => 'cn', 'data' => 'a'],
        ]]), 'searchField' => 'username', 'searchOper' => 'eq', 'searchString' => 'ann'];
        $options = getUserReportGridOptions();

        $this->assertSame('OR', $options['group_operator']);
        $this->assertEquals([
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['red']),
            new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'eq', ['o1']),
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['js', 'php']),
            new ExtraFieldFilter($double, ExtraFieldFilter::ANY),
        ], $options['extra_filters'], 'the first select of a double select, an unknown field and the -1 placeholder give no rule');
        $this->assertEquals([new GridFilter('email', 'cn', 'x@y'), new GridFilter('userDROP', 'cn', 'a')], $options['filters'], 'a -1, a list and an empty field are no column rule; the field keeps safe characters');
        $this->assertEquals(new GridFilter('username', 'eq', 'ann'), $options['search_filter']);

        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'DROP TABLE', 'rules' => []])];
        $this->assertSame('AND', getUserReportGridOptions()['group_operator']);
        $_REQUEST = ['filters' => json_encode(['groupOp' => 'OR', 'rules' => [['field' => 'email', 'op' => 'eq', 'data' => 'x']]])];
        $this->assertSame([], getUserReportGridOptions()['filters'], 'no search flag, no rule');
        $_REQUEST = ['_force_search' => 'true', 'filters' => json_encode(['groupOp' => 'OR', 'rules' => [['field' => 'email', 'op' => 'eq', 'data' => 'x']]])];
        $this->assertCount(1, getUserReportGridOptions()['filters'], 'a forced search');
        $_REQUEST = ['_search' => 'true', 'filters2' => json_encode(['groupOp' => 'OR', 'rules' => [['field' => 'email', 'op' => 'eq', 'data' => 'x']]]), 'filters' => json_encode(['groupOp' => 'AND', 'rules' => []])];
        $this->assertSame('OR', getUserReportGridOptions()['group_operator'], 'filters2 wins');
        $_REQUEST = ['_search' => 'true', 'filters' => ['not' => 'a string']];
        $this->assertSame([], getUserReportGridOptions()['filters']);
    }

    public function testTheGridRequestListsAndCountsTheUsersThroughTheOptions(): void
    {
        $this->fixtures();
        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'AND', 'rules' => [
            ['field' => 'extra_textfx'.$this->seq, 'op' => 'cn', 'data' => 'red'],
            ['field' => 'extra_selectfx'.$this->seq, 'op' => 'eq', 'data' => 'o1'],
        ]])];

        $this->assertSame(['ann'], $this->names($this->users(['userIds' => array_values($this->u), 'options' => getUserReportGridOptions()])));
        $this->assertSame(3, $this->users(['userIds' => array_values($this->u), 'options' => getUserReportGridOptions(), 'count' => true]), 'ann is in three courses');

        $_REQUEST = ['_search' => 'true', 'filters' => json_encode(['groupOp' => 'OR', 'rules' => [
            ['field' => 'extra_tagfx'.$this->seq, 'op' => 'cn', 'data' => ['java']],
            ['field' => 'email', 'op' => 'eq', 'data' => $this->email('cat')],
        ]])];
        // The rules are INNER JOINs: cat matches the e-mail but has no tag row, so the tag join drops her
        $this->assertSame(['dan'], $this->names($this->users(['userIds' => array_values($this->u), 'options' => getUserReportGridOptions()])));
    }

    public function testTheWorkUserListOrdersAndPagesTheStudentsOfTheCourse(): void
    {
        $this->fixtures();
        $code = $this->code('c1');
        $names = fn (array $ids): array => array_map(
            fn (int $id): string => $this->short((string) $this->conn()->fetchOne('SELECT username FROM user WHERE id = ?', [$id])),
            array_map('intval', $ids)
        );

        $this->assertSame(['ann', 'bob', 'dan', 'eve'], $names(getWorkUserList($code, 0, 0, 0, 0, 'lastname', 'asc')));
        $this->assertSame(['eve', 'dan', 'bob', 'ann'], $names(getWorkUserList($code, 0, 0, 0, 0, 'lastname', 'desc')));
        $this->assertSame(['eve', 'dan', 'bob', 'ann'], $names(getWorkUserList($code, 0, 0, 0, 0, 'firstname', 'desc')));
        // A page: the offset and the size must be both given (a first page, offset 0, is not cut)
        $this->assertSame(['bob', 'dan'], $names(getWorkUserList($code, 0, 0, 1, 2, 'lastname', 'asc')));
        $this->assertSame(['ann', 'bob', 'dan', 'eve'], $names(getWorkUserList($code, 0, 0, 0, 2, 'lastname', 'asc')));
        // Only firstname and lastname are sorted on
        $this->assertSame(4, \count(getWorkUserList($code, 0, 0, 0, 0, 'username; DROP TABLE user', 'asc')));
        $this->assertSame(4, \count(getWorkUserList($code, 0, 0, 0, 0, 'lastname', 'asc; DROP TABLE user')));
        // The session: the students (status 0) of the session
        $this->assertSame(['ann', 'zed'], $names(getWorkUserList($code, $this->s['s1'], 0, 0, 0, 'lastname', 'asc')));
        // The count
        $this->assertSame(4, (int) getWorkUserList($code, 0, 0, 0, 0, 'lastname', 'asc', true));
        $this->assertSame(2, (int) getWorkUserList($code, $this->s['s1'], 0, 0, 0, null, null, true));
    }

    // ------------------------------------------------------------------------------------------ scope

    public function testAnOrGroupMustNotEscapeTheUserListNorTheCourse(): void
    {
        $this->fixtures();

        // The grid scopes the report to the users the viewer follows (userIds) and the courses of the session.
        // The extra rule matches bob only: with an OR group it must not bring the users outside the list.
        $options = $this->extra([['text', 'cn', 'dark']], [], 'OR', ['code' => 'c1', 'userIds' => [$this->u['ann']]]);
        // ann is the only user of the list and does not match: bob matches but is not in the list. (The old SQL
        // appended the rule as "... AND 1 = 1 OR ( rule )" and returned bob: the OR escaped the list.)
        $this->assertSame([], $this->names($this->users($options)));
        $this->assertSame(0, $this->users($options + ['count' => true]));
        // In another course and on another URL too
        $options = $this->extra([['text', 'cn', 'dark']], [], 'OR', ['code' => 'c2']);
        $this->assertSame([], $this->names($this->users($options)));
    }

    // ------------------------------------------------------------------------------------------ shapes

    public function testRowShapes(): void
    {
        $this->fixtures();

        $rows = $this->users(['code' => 'c1']);
        $row = $rows[$this->u['bob']];
        $this->assertSame((int) $this->u['bob'], (int) $row['user_id']);
        $this->assertSame($this->username('bob'), $row['username']);
        $this->assertSame($this->email('bob'), $row['email']);
        $this->assertSame(STUDENT, (int) $row['status_rel']);
        $this->assertSame(1, (int) $row['status'], 'status is the one of the user, not of the relation');
        $this->assertArrayHasKey('is_tutor', $row);
        $this->assertArrayNotHasKey('status_session', $row);
        $this->assertSame(COURSEMANAGER, (int) $rows[$this->u['cat']]['status_rel']);
        // PINNED QUIRK: the branch "no course columns when a course code is given" tests a variable that is not
        // defined in getUserListFromCourseId(): the course columns are always selected
        foreach (['c_id', 'title', 'code'] as $column) {
            $this->assertArrayHasKey($column, $row, $column);
        }

        // Without a course code: the course columns and the id of the course
        $all = $this->users(['userIds' => [$this->u['bob']], 'courses' => [$this->c['c1']]]);
        $this->assertSame($this->c['c1'], (int) $all[$this->u['bob']]['c_id']);
        $this->assertSame('C1CODE', $all[$this->u['bob']]['code']);
        $this->assertArrayHasKey('title', $all[$this->u['bob']]);

        // In a session: the session columns
        $inSession = $this->users(['code' => 'c1', 'session' => $this->s['s1']]);
        $row = $inSession[$this->u['bob']];
        $this->assertSame(2, (int) $row['status_session']);
        $this->assertSame($this->s['s1'], (int) $row['session_id']);
        $this->assertSame('cu_s1', $row['session_name']);
        $this->assertSame($this->c['c1'], (int) $row['c_id']);
        $this->assertSame((int) $this->u['bob'], (int) $row['user_id']);
        $this->assertArrayHasKey('course_language', $row);
        $this->assertArrayHasKey('code', $row);
        $this->assertSame($this->username('bob'), $row['username']);
    }

    public function testTheRowKeysAreTheOnesTheCallersRead(): void
    {
        $this->fixtures();

        $expected = [
            'user_id', 'email', 'status', 'status_rel', 'is_tutor', 'username', 'firstname', 'lastname', 'official_code',
            'active', 'locale', 'picture_uri', 'phone', 'creator_id',
        ];
        $row = $this->users(['code' => 'c1'])[$this->u['bob']];
        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $row, $key);
        }
        $sessionRow = $this->users(['code' => 'c1', 'session' => $this->s['s1']])[$this->u['bob']];
        foreach (array_merge($expected, ['status_session', 'session_id', 'session_name', 'c_id', 'course_language', 'code']) as $key) {
            if ('status_rel' === $key || 'is_tutor' === $key) {
                continue;
            }
            $this->assertArrayHasKey($key, $sessionRow, $key);
        }
    }

    public function testTheExactStringKeysOfTheRows(): void
    {
        $this->fixtures();

        $user = ['active', 'address', 'api_token', 'biography', 'competences', 'confirmation_token', 'created_at', 'creator_id',
            'credentials_expire_at', 'credentials_expired', 'date_of_birth', 'diplomas', 'email', 'email_canonical', 'expired',
            'expires_at', 'firstname', 'gender', 'hr_dept_id', 'last_login', 'lastname', 'locale', 'locked', 'mfa_backup_codes',
            'mfa_enabled', 'mfa_last_used', 'mfa_secret', 'mfa_service', 'official_code', 'openarea', 'openid', 'password',
            'password_requested_at', 'password_updated_at', 'phone', 'picture_uri', 'productions', 'profile_completed',
            'roles', 'salt', 'status', 'teach', 'theme', 'timezone', 'updated_at', 'username', 'username_canonical', 'uuid', 'website'];
        $course = ['id', 'resource_node_id', 'expiration_date'];

        $row = $this->users(['code' => 'c1'])[$this->u['bob']];
        $this->assertSame(
            $this->sortedKeys(array_merge($user, $course, ['c_id', 'code', 'is_tutor', 'status_rel', 'title', 'user_id'])),
            $this->stringKeys($row)
        );
        // The id of the row is the one of the user with a course code ("SELECT DISTINCT course.title, ..., user.*")
        $this->assertSame((int) $this->u['bob'], (int) $row['id']);

        $row = $this->users(['code' => 'c1', 'session' => $this->s['s1']])[$this->u['bob']];
        $courseColumns = ['activate_legal', 'add_teachers_to_sessions_courses', 'code', 'course_type_id', 'creation_date', 'deleted_at',
            'department_name', 'department_url', 'description', 'directory', 'disk_quota', 'duration', 'introduction', 'language_id',
            'last_edit', 'last_visit', 'legal', 'popularity', 'registration_code', 'room_id', 'show_score', 'sticky', 'subscribe',
            'title', 'tutor_name', 'unsubscribe', 'video_url', 'visibility', 'visual_code'];
        $this->assertSame(
            $this->sortedKeys(array_merge($user, $course, $courseColumns, ['c_id', 'course_language', 'session_id', 'session_name', 'status_session', 'user_id'])),
            $this->stringKeys($row)
        );
        // PINNED QUIRK: in a session "course.*" comes after "user.*", so id, resource_node_id and expiration_date are the course's
        $this->assertSame((int) $this->c['c1'], (int) $row['id']);
        $this->assertSame((int) $this->u['bob'], (int) $row['user_id']);
        $this->assertSame('cu_c1', $row['title']);
        $this->assertSame(
            $this->conn()->fetchOne('SELECT isocode FROM language WHERE id = (SELECT MIN(id) FROM language)'),
            $row['course_language'],
            'the isocode of the language of the course'
        );
    }

    /**
     * @return list<string>
     */
    private function stringKeys(array $row): array
    {
        return $this->sortedKeys(array_filter(array_keys($row), 'is_string'));
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function sortedKeys(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    // ------------------------------------------------------------------------------------------ callers of the report

    public function testTheReportCountsOfTheGrid(): void
    {
        $this->fixtures();

        // get_count_user_list_from_course_code(): one number
        $count = CourseManager::get_count_user_list_from_course_code(false, null, [], [$this->u['ann'], $this->u['bob']], [$this->s['s1']], $this->extra([['text', 'cn', 'red']])['options']);
        $this->assertSame(2, (int) $count);
        $count = CourseManager::get_count_user_list_from_course_code(false, null, [], [$this->u['ann'], $this->u['bob']], [], $this->extra([['text', 'cn', 'red']])['options']);
        $this->assertSame(5, (int) $count, 'one row per user and course: ann three, bob two');
    }

    public function testTheReportRowsOfTheGridAreOnePerUserCourseAndSession(): void
    {
        $this->fixtures();

        // get_user_course_report: add_reports, no resume: a row per (user, course, session), not keyed by user
        $rows = CourseManager::get_user_list_from_course_code(
            null,
            null,
            null,
            null,
            null,
            null,
            true,
            false,
            null,
            [],
            [$this->u['ann']],
            null,
            [$this->s['s1'], $this->s['s2']]
        );
        $this->assertCount(3, $rows, 'ann: c1 in s1, c1 in s2, c2 in s2');
        $this->assertSame([0, 1, 2], array_keys($rows));
        foreach ($rows as $row) {
            foreach (['course', 'user', 'email', 'time', 'certificate', 'progress_100', 'progress', 'user_id'] as $key) {
                $this->assertArrayHasKey($key, $row, $key);
            }
            $this->assertSame((int) $this->u['ann'], (int) $row['user_id']);
            $this->assertSame($this->email('ann'), $row['email']);
            $this->assertSame('0%', $row['progress']);
        }
        $courses = array_column($rows, 'course');
        sort($courses);
        $this->assertSame(['cu_c1 (cu_s1) ', 'cu_c1 (cu_s2) ', 'cu_c2 (cu_s2) '], $courses, 'the title of the course and the name of the session');

        // The courses of the base courses (no session)
        $rows = CourseManager::get_user_list_from_course_code(
            null,
            null,
            null,
            null,
            null,
            null,
            true,
            false,
            null,
            [],
            [$this->u['ann']],
            null,
            null
        );
        $this->assertCount(3, $rows, 'ann: c1, c2, c3');
        $courses = array_column($rows, 'course');
        sort($courses);
        $this->assertSame(['cu_c1', 'cu_c2', 'cu_c3'], $courses);
    }

    public function testTheResumedReportCountIsTheNumberOfRowsOfTheCountQuery(): void
    {
        $this->fixtures();

        // get_count_user_list_from_course_code(true, ['ruc']...): without a "ruc" user extra field there is no join,
        // and "SELECT COUNT(*)" is a single row whatever the number of users: PINNED QUIRK, the resumed grid has one page
        $this->assertFalse((bool) UserManager::get_extra_field_information_by_name('ruc'));
        $count = CourseManager::get_count_user_list_from_course_code(true, ['ruc'], [], [$this->u['ann'], $this->u['bob']], [$this->s['s1']]);
        $this->assertSame(1, (int) $count);
        $count = CourseManager::get_count_user_list_from_course_code(true, ['ruc'], [], [$this->u['ann'], $this->u['bob']], [$this->s['s1']], $this->extra([['text', 'cn', 'red']])['options']);
        $this->assertSame(1, (int) $count);
    }

    public function testTheResumedReportCountWithACompanyFieldIsTheNumberOfCompanies(): void
    {
        $this->fixtures();
        $ruc = $this->field('ruc', 1);
        $this->value($ruc, $this->u['ann'], 'ACME');
        $this->value($ruc, $this->u['bob'], 'ACME');
        $this->value($ruc, $this->u['cat'], 'GLOBEX');

        // The old count query ended with "GROUP BY value" (a column that does not exist) and failed: it counts the
        // groups now
        $users = [$this->u['ann'], $this->u['bob'], $this->u['cat']];
        $this->assertSame(2, (int) CourseManager::get_count_user_list_from_course_code(true, ['ruc'], [], $users, []));
        $this->assertSame(1, (int) CourseManager::get_count_user_list_from_course_code(true, ['ruc'], [], [$this->u['ann'], $this->u['bob']], []));
        $this->assertSame(0, (int) CourseManager::get_count_user_list_from_course_code(true, ['ruc'], [], [$this->u['dan']], []), 'dan has no company');
    }

    public function testTheResumedReportGroupsTheUsersByTheCompanyField(): void
    {
        $this->fixtures();
        $ruc = $this->field('ruc', 1);
        $this->value($ruc, $this->u['ann'], 'ACME');
        $this->value($ruc, $this->u['bob'], 'ACME');
        $this->value($ruc, $this->u['cat'], 'GLOBEX');

        $rows = CourseManager::get_user_list_from_course_code(
            null,
            null,
            null,
            null,
            null,
            null,
            true,
            true,
            ['ruc'],
            [],
            [$this->u['ann'], $this->u['bob'], $this->u['cat']],
            null,
            [$this->s['s1']]
        );
        $this->assertSame(['ACME'], array_keys($rows), 'ann and bob are in s1, cat is not');
        $this->assertSame(2, $rows['ACME']['count_users']);
        $this->assertSame('ACME', $rows['ACME']['extra_ruc']);
        foreach (['training_hours', 'count_users_registered', 'average_hours_per_user', 'count_certificates'] as $key) {
            $this->assertArrayHasKey($key, $rows['ACME'], $key);
        }
    }

    // ------------------------------------------------------------------------------------------ helpers

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * Calls the list with the arguments of the test (code, session, status, count, active, keyword, userIds, courses,
     * sessions, limit [start, count], order [column => direction], options).
     *
     * @return array<int, array<string, mixed>>|int
     */
    private function users(array $p): array|int
    {
        $limit = $p['limit'] ?? null;
        $order = $p['order'] ?? null;
        $code = isset($p['code']) ? $this->code($p['code']) : null;
        // Several courses of the same list only match through numbers (see the quirk), the key is the one of the test
        $courses = $p['courses'] ?? [];
        // The grid restricts the report to the fixture users (the database holds users of other tests)
        $userIds = $p['userIds'] ?? [];

        return CourseManager::get_user_list_from_course_code(
            $code,
            $p['session'] ?? 0,
            $limit,
            $order,
            $p['status'] ?? null,
            $p['count'] ?? null,
            false,
            false,
            [],
            $courses,
            $userIds,
            $p['active'] ?? null,
            $p['sessions'] ?? [],
            $p['keyword'] ?? '',
            $p['options'] ?? []
        );
    }

    private function code(string $key): string
    {
        return strtoupper($key).'CODE';
    }

    /**
     * @return list<string> the usernames (without the unique prefix) in the order of the list
     */
    private function names(array|int $rows): array
    {
        $this->assertIsArray($rows);

        return array_values(array_map(fn (array $row): string => $this->short((string) $row['username']), $rows));
    }

    private function short(string $username): string
    {
        return preg_replace('/^cu\d+_/', '', preg_replace('/_\d+$/', '', $username));
    }

    /**
     * @return list<string> the usernames in order
     */
    private function order(array $p): array
    {
        return $this->names($this->users($p));
    }

    /**
     * The arguments of the list for the extra field rules and the column rules of the grid (rules:
     * [fieldKey, operator, value|list]; columns: [column, operator, value]), merged with $more. The shape of the
     * options is the one place that knows what the function takes.
     *
     * @return array<string, mixed>
     */
    private function extra(array $rules, array $tags = [], string $group = 'AND', array $more = [], array $columns = []): array
    {
        $filters = [];
        foreach ($rules as [$key, $op, $value]) {
            $filters[] = new ExtraFieldFilter(
                $this->f[$key],
                'select' === $key ? ExtraFieldFilter::OPTION : ExtraFieldFilter::VALUE,
                $op,
                array_map('strval', (array) $value)
            );
        }
        if ([] !== $tags) {
            $filters[] = new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', $tags);
        }
        $gridFilters = [];
        foreach ($columns as [$column, $op, $value]) {
            $gridFilters[] = new GridFilter($column, $op, (string) $value);
        }
        // The users of the fixtures only (the database holds the users of other tests)
        $more += ['userIds' => array_values($this->u), 'code' => null];
        if (null === $more['code']) {
            unset($more['code']);
        }

        return $more + ['options' => ['extra_filters' => $filters, 'filters' => $gridFilters, 'group_operator' => $group]];
    }

    private function email(string $name): string
    {
        return $this->username($name).'@example.com';
    }

    private function username(string $name): string
    {
        return $this->nameOf[$name];
    }

    /**
     * @var array<string, string>
     */
    private array $nameOf = [];

    private function fixtures(): void
    {
        $this->seq++;
        foreach (['c1', 'c2', 'c3'] as $key) {
            $this->c[$key] = $this->rawCourse($key);
        }
        // ann: c1 student (extra text red, tags js and php, select o1), also c2. bob: c1 student (coach in s1).
        // cat: c1 teacher. dan: c1 student. eve: c1 student, inactive. fay: c1 HR (rrhh), gus: c1 soft deleted.
        $spec = [
            'ann' => ['official_code' => 'B1'],
            'bob' => ['official_code' => 'B2'],
            'cat' => ['official_code' => 'B2'],
            'dan' => ['official_code' => 'B3'],
            'eve' => ['official_code' => 'A0', 'active' => 0],
            'fay' => [],
            'gus' => ['active' => -2],
            'zed' => ['no_url' => true],
        ];
        foreach ($spec as $key => $attributes) {
            $this->u[$key] = $this->rawUser($key, $attributes);
        }
        // Several relations that are not course users
        $this->cru('c1', 'ann', STUDENT);
        $this->cru('c1', 'bob', STUDENT);
        $this->cru('c1', 'cat', COURSEMANAGER);
        $this->cru('c1', 'dan', STUDENT);
        $this->cru('c1', 'eve', STUDENT);
        $this->cru('c1', 'fay', COURSEMANAGER, COURSE_RELATION_TYPE_RRHH);
        $this->cru('c1', 'gus', STUDENT);
        $this->cru('c2', 'ann', STUDENT);
        foreach (['ann', 'bob', 'cat', 'dan', 'eve', 'zed'] as $key) {
            $this->cru('c3', $key, STUDENT);
        }

        $this->s['s1'] = $this->session('cu_s1');
        $this->s['s2'] = $this->session('cu_s2');
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)', [$this->s['s1'], $this->c['c1']]);
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)', [$this->s['s2'], $this->c['c1']]);
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)', [$this->s['s2'], $this->c['c2']]);
        $this->scu('s1', 'c1', 'ann', 0);
        $this->scu('s1', 'c1', 'bob', 2);
        $this->scu('s2', 'c1', 'ann', 0);
        $this->scu('s2', 'c2', 'ann', 0);
        $this->scu('s2', 'c1', 'bob', 0);
        $this->scu('s2', 'c1', 'eve', 0);
        $this->scu('s2', 'c1', 'gus', 0);
        $this->scu('s1', 'c1', 'zed', 0);

        foreach (['text' => 1, 'select' => 4, 'tag' => 10] as $key => $valueType) {
            $this->f[$key] = $this->field($key.'fx'.$this->seq, $valueType);
        }
        foreach ([['ann', 'red'], ['bob', 'dark red;blue'], ['cat', '10'], ['dan', '1']] as [$key, $v]) {
            $this->value($this->f['text'], $this->u[$key], $v);
        }
        foreach (['o1', 'o2', 'o3'] as $o) {
            $this->option($this->f['select'], $o);
        }
        $this->value($this->f['select'], $this->u['ann'], 'o1');
        $this->value($this->f['select'], $this->u['bob'], 'o2');
        $this->value($this->f['select'], $this->u['cat'], 'o1');
        $this->value($this->f['select'], $this->u['dan'], 'not-an-option');
        $this->tag($this->u['ann'], 'js');
        $this->tag($this->u['ann'], 'php');
        $this->tag($this->u['bob'], 'php');
        $this->tag($this->u['dan'], 'java');
    }

    private function rawUser(string $key, array $attributes): int
    {
        $name = 'cu'.$this->seq.'_'.$key.'_'.getmypid();
        $this->nameOf[$key] = $name;
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, 1, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), ?)',
            [
                $name, $name, $name.'@example.com', $name.'@example.com', 'F'.$key, 'L'.$key,
                json_encode(['ROLE_TEACHER']), $attributes['active'] ?? 1, $attributes['official_code'] ?? '',
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($attributes['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);
        }

        return $id;
    }

    private function rawCourse(string $key): int
    {
        $code = $this->code($key);
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['cu_'.$key, $code, $code, $code.$this->seq]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function cru(string $course, string $user, int $status, int $relationType = 0): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, relation_type, status, is_tutor, sort, user_course_cat, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 0, 0, 0, 0, 0)',
            [$this->u[$user], $this->c[$course], $relationType, $status]
        );
    }

    private function session(string $title): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position, description)
             VALUES (?, 0, 0, 0, 1, 0, 0, \'\')',
            [$title]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);

        return $id;
    }

    private function scu(string $session, string $course, string $user, int $status): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress) VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$this->s[$session], $this->c[$course], $this->u[$user], $status]
        );
    }

    private function field(string $variable, int $valueType): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (1, ?, ?, ?, 0, 1, 1, 1, 1, \'2020-01-01 00:00:00\', 0)',
            [$valueType, $variable, $variable.' label']
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function value(int $fieldId, int $itemId, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_values (field_id, field_value, item_id, comment, created_at, updated_at)
             VALUES (?, ?, ?, \'\', \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\')',
            [$fieldId, $value, $itemId]
        );
    }

    private function option(int $fieldId, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, 0)',
            [$fieldId, $value, $value]
        );
    }

    private function tag(int $itemId, string $tag): void
    {
        $fieldId = $this->f['tag'];
        $tagId = $this->conn()->fetchOne('SELECT id FROM tag WHERE field_id = ? AND tag = ?', [$fieldId, $tag]);
        if (false === $tagId) {
            $this->conn()->executeStatement('INSERT INTO tag (field_id, tag, count) VALUES (?, ?, 1)', [$fieldId, $tag]);
            $tagId = (int) $this->conn()->lastInsertId();
        }
        $this->conn()->executeStatement('INSERT INTO extra_field_rel_tag (field_id, tag_id, item_id) VALUES (?, ?, ?)', [$fieldId, $tagId, $itemId]);
    }
}
